<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * PR 129: the user and app password foreign keys have indexes.
 */
class ForeignKeyIndexesTest extends TestCase
{
    use RefreshDatabase;

    private const INDEXES = [
        'app_passwords' => ['app_passwords_user_id_index' => ['user_id']],
        'push_subscriptions' => [
            'push_subscriptions_user_id_index' => ['user_id'],
            'push_subscriptions_app_password_id_index' => ['app_password_id'],
        ],
    ];

    public function test_the_migration_adds_the_indexes_and_removes_them_again(): void
    {
        $this->assertIndexes(true);

        $migration = require database_path('migrations/2026_12_19_000000_index_user_foreign_keys.php');
        $migration->down();
        $this->assertIndexes(false);

        $migration->up();
        $this->assertIndexes(true);
    }

    private function assertIndexes(bool $present): void
    {
        foreach (self::INDEXES as $table => $expected) {
            $indexes = collect(Schema::getIndexes($table))->mapWithKeys(fn (array $index): array => [$index['name'] => $index['columns']]);

            foreach ($expected as $name => $columns) {
                if ($present) {
                    $this->assertSame($columns, $indexes->get($name), $table.' has no index '.$name.'.');
                } else {
                    $this->assertFalse($indexes->has($name), $table.' still has '.$name.'.');
                }
            }
        }
    }
}
