<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Fixed advance amount (INR) a guest pays to hold a booking. The balance
 * (total minus advance) is collected after admin confirmation. Nullable in the
 * schema so existing rows survive; the application refuses bookings for a
 * property until an amount is set.
 */
final class AddAdvanceAmountToPropertiesTable extends AbstractMigration
{
    public function up(): void
    {
        $this->table('properties')
            ->addColumn('advance_amount', 'decimal', [
                'precision' => 10,
                'scale' => 2,
                'null' => true,
                'after' => 'price_per_day',
            ])
            ->update();
    }

    public function down(): void
    {
        $this->table('properties')
            ->removeColumn('advance_amount')
            ->update();
    }
}
