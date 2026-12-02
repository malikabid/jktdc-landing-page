<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePropertyBlackoutsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('property_blackouts');
        $table
            ->addColumn('property_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('start_date', 'date', ['null' => false])
            ->addColumn('end_date', 'date', ['null' => false])
            ->addColumn('reason', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('created_by', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['property_id'])
            ->addIndex(['property_id', 'start_date', 'end_date'], ['name' => 'idx_property_blackouts_dates'])
            ->addForeignKey('property_id', 'properties', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('created_by', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('property_blackouts')->drop()->save();
    }
}
