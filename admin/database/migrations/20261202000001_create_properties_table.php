<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePropertiesTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('properties');
        $table
            ->addColumn('title', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('slug', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('type', 'enum', [
                'values' => ['marriage_hall', 'tourist_hut'],
                'null' => false,
            ])
            ->addColumn('district', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('address', 'text', ['null' => false])
            ->addColumn('map_url', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('description', 'text', ['null' => true])
            ->addColumn('price_per_day', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false])
            ->addColumn('capacity', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('amenities', 'json', ['null' => true])
            ->addColumn('is_available', 'boolean', ['default' => true, 'null' => false])
            ->addColumn('unavailable_reason', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('min_stay_days', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('max_stay_days', 'integer', ['signed' => false, 'default' => 30, 'null' => false])
            ->addColumn('advance_booking_days', 'integer', ['signed' => false, 'default' => 90, 'null' => false])
            ->addColumn('maintenance_days', 'integer', ['signed' => false, 'default' => 1, 'null' => false])
            ->addColumn('status', 'enum', [
                'values' => ['draft', 'published'],
                'default' => 'draft',
                'null' => false,
            ])
            ->addColumn('created_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('updated_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['slug'], ['unique' => true])
            ->addIndex(['type'])
            ->addIndex(['district'])
            ->addIndex(['status'])
            ->addIndex(['is_available'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('updated_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('properties')->drop()->save();
    }
}
