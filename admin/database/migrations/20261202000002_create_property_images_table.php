<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePropertyImagesTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('property_images');
        $table
            ->addColumn('property_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('file_path', 'string', ['limit' => 500, 'null' => false])
            ->addColumn('sort_order', 'integer', ['default' => 0, 'null' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', [
                'default' => 'CURRENT_TIMESTAMP',
                'update' => 'CURRENT_TIMESTAMP',
            ])
            ->addIndex(['property_id'])
            ->addForeignKey('property_id', 'properties', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();
    }

    public function down(): void
    {
        $this->table('property_images')->drop()->save();
    }
}
