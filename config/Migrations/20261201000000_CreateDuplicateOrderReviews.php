<?php
declare(strict_types=1);

use Migrations\BaseMigration;

final class CreateDuplicateOrderReviews extends BaseMigration
{
    public function change(): void
    {
        $this->table('duplicate_order_reviews')
            ->addColumn('branch', 'string', ['limit' => 100])
            ->addColumn('first_number', 'string', ['limit' => 50])
            ->addColumn('second_number', 'string', ['limit' => 50])
            ->addColumn('decision', 'string', ['limit' => 12])
            ->addColumn('score', 'integer')
            ->addColumn('user_id', 'integer')
            ->addColumn('created', 'datetime')
            ->addColumn('undone_by', 'integer', ['null' => true])
            ->addColumn('undone_at', 'datetime', ['null' => true])
            // Active rows use 1. NULL allows multiple undone decisions in the pair's history.
            ->addColumn('active_slot', 'integer', ['null' => true])
            ->addIndex(['branch', 'first_number', 'second_number', 'active_slot'], ['unique' => true, 'name' => 'duplicate_review_active_pair'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'RESTRICT'])
            ->addForeignKey('undone_by', 'users', 'id', ['delete' => 'RESTRICT'])
            ->create();
    }
}
