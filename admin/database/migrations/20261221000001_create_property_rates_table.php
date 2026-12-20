<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Labelled rates shown to guests (e.g. member, non-member, banquet hall).
 * The booking total still uses properties.price_per_day.
 */
final class CreatePropertyRatesTable extends AbstractMigration
{
    public function up(): void
    {
        $this->table('property_rates')
            ->addColumn('property_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('label', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('amount', 'decimal', ['precision' => 10, 'scale' => 2, 'null' => false])
            ->addColumn('sort_order', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['property_id', 'sort_order'], ['name' => 'idx_property_rates_order'])
            ->addForeignKey('property_id', 'properties', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('property_rates')->drop()->save();
    }
}
