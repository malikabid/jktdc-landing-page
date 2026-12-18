<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Marks bookings made while Dev Mode was on. Test bookings are invalid, never
 * block dates for real guests, send no guest emails, and are excluded from stats.
 */
final class AddIsTestToBookingsTable extends AbstractMigration
{
    public function up(): void
    {
        $this->table('bookings')
            ->addColumn('is_test', 'boolean', ['default' => false, 'null' => false, 'after' => 'status'])
            ->addIndex(['is_test'], ['name' => 'idx_bookings_is_test'])
            ->update();
    }

    public function down(): void
    {
        $this->table('bookings')
            ->removeIndexByName('idx_bookings_is_test')
            ->removeColumn('is_test')
            ->update();
    }
}
