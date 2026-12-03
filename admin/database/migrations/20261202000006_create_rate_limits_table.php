<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateRateLimitsTable extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('rate_limits');
        $table
            ->addColumn('key', 'string', ['limit' => 191, 'null' => false])
            ->addColumn('window_start', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('hits', 'integer', ['signed' => false, 'default' => 0, 'null' => false])
            ->addIndex(['key', 'window_start'], ['unique' => true, 'name' => 'uniq_rate_limits_key_window'])
            ->addIndex(['key'])
            ->create();
    }

    public function down(): void
    {
        $this->table('rate_limits')->drop()->save();
    }
}
