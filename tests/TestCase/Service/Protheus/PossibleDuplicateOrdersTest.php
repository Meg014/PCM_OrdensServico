<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Protheus;

use App\Service\Protheus\PossibleDuplicateOrders;
use App\Service\Protheus\ProtheusQueries;
use PHPUnit\Framework\TestCase;

final class PossibleDuplicateOrdersTest extends TestCase
{
    private function order(string $number, string $text): array
    {
        return ['number' => $number, 'description' => $text, 'branch' => '01', 'asset_code' => 'RB-3002',
            'asset_name' => 'Redutor', 'service_name' => 'Manutenção', 'cost_center' => '123'];
    }

    private function pairs(array $rows, array $query = []): array
    {
        $result = (new PossibleDuplicateOrders())->compare($rows, PossibleDuplicateOrders::filters($query));

        return array_merge([], ...array_column($result['groups'], 'pairs'));
    }

    public function testOnlySameAssetAndBranchAndRelevantWordsQualify(): void
    {
        $a = $this->order('008549', 'TROCAR ROLAMENTO DO REDUTOR');
        $b = $this->order('008594', 'Troca rolamento redutor');
        $c = $this->order('009985', 'trocar rolamento lado acionamento do redutor');
        $rows = [$a, $b, $c, $this->order('4', 'Limpeza de painel'),
            array_replace($a, ['branch' => '02']), array_replace($a, ['asset_code' => 'RB-3003'])];
        $pairs = $this->pairs($rows, ['asset' => 'REDU', 'number' => '008549']);
        self::assertCount(2, $pairs);
        self::assertSame(['troca', 'rolamento', 'redutor'], $pairs[0]['words']);
        self::assertSame('alta', $pairs[0]['level']);
        self::assertSame('media', $pairs[1]['level']);
        self::assertCount(0, $this->pairs($rows, ['cost_center' => '999']));
    }

    public function testNormalizationServiceFallbackAndThresholds(): void
    {
        $a = $this->order('01', 'REVISÃO: da bomba!');
        $b = $this->order('02', '  revisao   BOMBA ');
        $c = array_replace($this->order('03', ''), ['service_name' => 'Revisão bomba']);
        $rows = [$a, $b, $c, $this->order('04', 'da e do')];
        self::assertSame([100, 100, 100], array_column($this->pairs($rows, ['level' => 'alta']), 'score'));
        self::assertSame([], $this->pairs($rows, ['level' => 'media']));
        self::assertTrue(ProtheusQueries::allows(ProtheusQueries::OPEN_FOR_COMPARISON));
        self::assertFalse(ProtheusQueries::allows(ProtheusQueries::OPEN_FOR_COMPARISON . ' '));
    }

    public function testPaginationKeepsEveryPair(): void
    {
        $rows = array_map(fn($i) => $this->order((string)$i, 'Trocar bomba'), range(1, 11));
        $first = $this->pairs($rows);
        $second = $this->pairs($rows, ['page' => '2']);
        self::assertCount(50, $first);
        self::assertCount(5, $second);
        self::assertNotContains($first[49], $second);
    }
}
