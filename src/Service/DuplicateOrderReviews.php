<?php
declare(strict_types=1);

namespace App\Service;

use App\Service\Protheus\PossibleDuplicateOrders;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\ConnectionManager;
use DomainException;

final class DuplicateOrderReviews
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? ConnectionManager::get('default');
    }

    public function enabled(): bool
    {
        return $this->db->getDriver() instanceof Postgres;
    }

    private function requirePostgres(): void
    {
        if (!$this->enabled()) {
            throw new DomainException('O registro de análises requer PostgreSQL local.');
        }
    }

    public function active(): array
    {
        $this->requirePostgres();
        $active = [];
        foreach ($this->db->execute('SELECT * FROM duplicate_order_reviews WHERE active_slot = 1 ORDER BY id DESC')->fetchAll('assoc') as $row) {
            $active[PossibleDuplicateOrders::pairKey($row['branch'], $row['first_number'], $row['second_number'])] = $row;
        }
        return $active;
    }

    public function decide(array $input, array $openOrders, int $userId): void
    {
        $this->requirePostgres();
        $decision = $input['decision'] ?? null;
        $branch = $input['branch'] ?? null;
        $first = $input['first_number'] ?? null;
        $second = $input['second_number'] ?? null;
        if (!in_array($decision, ['confirmed', 'dismissed'], true) || !is_string($branch)
            || !is_string($first) || !is_string($second) || $first === $second) {
            throw new DomainException('Selecione uma decisão para um par válido.');
        }
        if (strcmp($first, $second) > 0) {
            [$first, $second] = [$second, $first];
        }
        $rows = array_filter($openOrders, static fn($row) => $row['branch'] === $branch
            && in_array($row['number'], [$first, $second], true));
        $analysis = (new PossibleDuplicateOrders())->compare($rows, PossibleDuplicateOrders::filters([]));
        $group = reset($analysis['groups']);
        if (count($rows) !== 2 || !$group) {
            throw new DomainException('O par deixou de ser uma possível duplicidade aberta. Atualize a lista.');
        }
        $record = $this->db->execute('INSERT INTO duplicate_order_reviews
            (branch, first_number, second_number, decision, score, user_id, created, active_slot)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1)
            ON CONFLICT (branch, first_number, second_number, active_slot) DO NOTHING RETURNING id',
            [$branch, $first, $second, $decision, $group['pairs'][0]['score'], $userId, gmdate('Y-m-d H:i:s')]);
        if (!$record->fetch()) {
            throw new DomainException('Este par já foi analisado. Consulte o histórico.');
        }
    }

    public function undo(int $id, int $userId): void
    {
        $this->requirePostgres();
        $changed = $this->db->execute('UPDATE duplicate_order_reviews SET active_slot = NULL, undone_by = ?, undone_at = ?
            WHERE id = ? AND active_slot = 1 RETURNING id', [$userId, gmdate('Y-m-d H:i:s'), $id]);
        if (!$changed->fetch()) {
            throw new DomainException('Esta decisão já foi desfeita ou não existe.');
        }
    }

    public function history(int $page): array
    {
        $this->requirePostgres();
        return $this->db->execute('SELECT r.*, u.nome AS author, rev.nome AS undo_author FROM duplicate_order_reviews r
            JOIN users u ON u.id = r.user_id LEFT JOIN users rev ON rev.id = r.undone_by
            ORDER BY r.id DESC LIMIT 51 OFFSET ?', [($page - 1) * 50])->fetchAll('assoc');
    }
}
