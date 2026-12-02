<?php
declare(strict_types=1);

namespace App\Service\Protheus;

use InvalidArgumentException;
use Transliterator;

final class PossibleDuplicateOrders
{
    private const PAGE_SIZE = 50;
    private const STOP_WORDS = ['a', 'o', 'as', 'os', 'de', 'da', 'do', 'das', 'dos', 'e', 'em', 'no', 'na', 'nos', 'nas', 'para', 'por', 'com', 'um', 'uma'];

    public static function filters(array $query): array
    {
        $filters = [];
        foreach (['asset', 'number', 'cost_center', 'level'] as $key) {
            $value = $query[$key] ?? '';
            if (!is_string($value) || mb_strlen($value) > 100) {
                throw new InvalidArgumentException('Revise os filtros. Cada campo aceita até 100 caracteres.');
            }
            $filters[$key] = trim($value);
        }
        $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($page === false || !in_array($filters['level'], ['', 'alta', 'media'], true)) {
            throw new InvalidArgumentException('Página ou nível de semelhança inválido.');
        }

        return $filters + ['page' => $page];
    }

    public static function withoutRoutes(array $orders): array
    {
        return array_values(array_filter($orders, static fn($row) => !OrderDescriptions::usesEquipmentDescription(
            $row['asset_code'], $row['equipment_family']
        )));
    }

    /** Each page contains up to 50 pairs. SQL orders the input by branch, asset and number. */
    public function compare(array $rows, array $filters, array $activeReviews = []): array
    {
        $fold = Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()');
        $groups = [];
        $assetFilter = $fold->transliterate($filters['asset']);
        foreach ($rows as $row) {
            if ($row['asset_code'] === '') {
                continue;
            }
            if ($assetFilter !== '' && !str_contains($fold->transliterate($row['asset_code'] . ' ' . $row['asset_name']), $assetFilter)) {
                continue;
            }
            $row['description'] = OrderDescriptions::maintenance(OrderDescriptions::text($row['description']));
            $text = trim((string)$row['description']);
            $text = $fold->transliterate($text === '' ? (string)$row['service_name'] : $text);
            $words = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
            $words = array_values(array_diff($words, self::STOP_WORDS));
            if (!$words) {
                continue;
            }
            // Consecutive letter pairs retain textual similarity between e.g. "troca" and "trocar".
            $letters = mb_str_split(implode(' ', $words));
            $bigrams = [];
            for ($i = 1; $i < count($letters); $i++) {
                $bigrams[$letters[$i - 1] . $letters[$i]] = true;
            }
            // Preserve the original spelling for bigrams and recognize the common action in both forms.
            $tokens = array_fill_keys(array_map(static fn($word) => $word === 'trocar' ? 'troca' : $word, $words), true);
            $groups[$row['branch'] . "\0" . $row['asset_code']][] = compact('row', 'tokens', 'bigrams');
        }

        $skip = ($filters['page'] - 1) * self::PAGE_SIZE;
        $seen = 0;
        $result = [];
        foreach ($groups as $key => $orders) {
            foreach ($orders as $i => $left) {
                for ($j = $i + 1; $j < count($orders); $j++) {
                    $right = $orders[$j];
                    $a = $left['row'];
                    $b = $right['row'];
                    if ($activeReviews && isset($activeReviews[self::pairKey($a['branch'], $a['number'], $b['number'])])) {
                        continue;
                    }
                    if ($filters['number'] !== '' && !in_array($filters['number'], [$a['number'], $b['number']], true)) {
                        continue;
                    }
                    if ($filters['cost_center'] !== '' && !in_array($filters['cost_center'], [$a['cost_center'], $b['cost_center']], true)) {
                        continue;
                    }
                    $common = array_intersect_key($left['tokens'], $right['tokens']);
                    if (!$common) {
                        continue;
                    }
                    $wordDice = 2 * count($common) / (count($left['tokens']) + count($right['tokens']));
                    $letterTotal = count($left['bigrams']) + count($right['bigrams']);
                    $letterDice = $letterTotal ? 2 * count(array_intersect_key($left['bigrams'], $right['bigrams'])) / $letterTotal : 1;
                    $score = (int)round(100 * (0.55 * $wordDice + 0.45 * $letterDice));
                    $level = $score >= 85 ? 'alta' : 'media';
                    if ($score < 65 || ($filters['level'] !== '' && $filters['level'] !== $level)) {
                        continue;
                    }
                    if (++$seen <= $skip) {
                        continue;
                    }
                    if ($seen > $skip + self::PAGE_SIZE) {
                        return ['groups' => $result, 'more' => true];
                    }
                    $result[$key]['asset'] = $a;
                    $result[$key]['pairs'][] = ['orders' => [$a, $b], 'score' => $score, 'level' => $level, 'words' => array_keys($common)];
                }
            }
        }

        return ['groups' => $result, 'more' => false];
    }

    public static function pairKey(string $branch, string $a, string $b): string
    {
        return json_encode(strcmp($a, $b) <= 0 ? [$branch, $a, $b] : [$branch, $b, $a], JSON_THROW_ON_ERROR);
    }

    /** Confirmations depend on both identities still being open, even if the descriptions change. */
    public static function openConfirmations(array $orders, array $reviews, array $filters): array
    {
        $fold = Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC; Lower()');
        $asset = $fold->transliterate($filters['asset']);
        $open = [];
        foreach ($orders as $row) {
            $open[$row['branch']][$row['number']] = $row;
        }
        $pairs = [];
        foreach ($reviews as $review) {
            $branch = $review['branch'];
            $a = $open[$branch][$review['first_number']] ?? null;
            $b = $open[$branch][$review['second_number']] ?? null;
            if ($review['decision'] !== 'confirmed' || !$a || !$b) {
                continue;
            }
            if ($filters['number'] !== '' && !in_array($filters['number'], [$a['number'], $b['number']], true)) continue;
            if ($filters['cost_center'] !== '' && !in_array($filters['cost_center'], [$a['cost_center'], $b['cost_center']], true)) continue;
            if ($filters['level'] !== '' && $filters['level'] !== ($review['score'] >= 85 ? 'alta' : 'media')) continue;
            if ($asset !== '' && !str_contains($fold->transliterate($a['asset_code'] . ' ' . $a['asset_name']), $asset)
                && !str_contains($fold->transliterate($b['asset_code'] . ' ' . $b['asset_name']), $asset)) continue;
            $pairs[] = $review + ['orders' => [$a, $b]];
        }
        return $pairs;
    }
}
