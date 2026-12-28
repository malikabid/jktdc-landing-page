<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * advance_amount is charged now; balance_amount is due later. balance_due_at is
 * set when admin confirms the booking (verified_at plus the balance_due_hours
 * setting). Older bookings keep these null and show the full total as before.
 */
final class AddAdvanceFieldsToBookingsTable extends AbstractMigration
{
    public function up(): void
    {
        $this->table('bookings')
            ->addColumn('advance_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true, 'after' => 'total_amount'])
            ->addColumn('balance_amount', 'decimal', ['precision' => 12, 'scale' => 2, 'null' => true, 'after' => 'advance_amount'])
            ->addColumn('balance_due_at', 'datetime', ['null' => true, 'after' => 'verified_at'])
            ->update();
    }

    public function down(): void
    {
        $this->table('bookings')
            ->removeColumn('balance_due_at')
            ->removeColumn('balance_amount')
            ->removeColumn('advance_amount')
            ->update();
    }
}
