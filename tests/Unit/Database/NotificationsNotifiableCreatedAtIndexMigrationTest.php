<?php

namespace Tests\Unit\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationsNotifiableCreatedAtIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_06_120000_add_notifications_notifiable_created_at_index.php';

    private const INDEX = 'notifications_notifiable_created_idx';

    private const EQUIVALENT = 'notifications_manual_equiv_idx';

    /**
     * @var list<string>
     */
    private const COLUMNS = ['notifiable_type', 'notifiable_id', 'created_at'];

    public function test_migration_adds_and_removes_the_composite_index(): void
    {
        $this->assertSame(self::COLUMNS, $this->columnsFor(self::INDEX));

        Artisan::call('migrate:rollback', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        $this->assertSame([], $this->columnsFor(self::INDEX));

        Artisan::call('migrate', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        $this->assertSame(self::COLUMNS, $this->columnsFor(self::INDEX));
    }

    public function test_migration_skips_when_an_equivalent_index_already_exists(): void
    {
        Artisan::call('migrate:rollback', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(self::COLUMNS, self::EQUIVALENT);
        });

        Artisan::call('migrate', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        $this->assertSame([], $this->columnsFor(self::INDEX));
        $this->assertSame(self::COLUMNS, $this->columnsFor(self::EQUIVALENT));
        $this->assertSame(1, $this->indexesOnColumns());

        Artisan::call('migrate:rollback', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex(self::EQUIVALENT);
        });

        Artisan::call('migrate', [
            '--path' => self::MIGRATION,
            '--force' => true,
        ]);

        $this->assertSame(self::COLUMNS, $this->columnsFor(self::INDEX));
        $this->assertSame([], $this->columnsFor(self::EQUIVALENT));
    }

    /**
     * @return list<string>
     */
    private function columnsFor(string $indexName): array
    {
        foreach (Schema::getIndexes('notifications') as $index) {
            if (($index['name'] ?? null) === $indexName) {
                return array_values($index['columns'] ?? []);
            }
        }

        return [];
    }

    private function indexesOnColumns(): int
    {
        $matches = 0;

        foreach (Schema::getIndexes('notifications') as $index) {
            if (($index['columns'] ?? []) === self::COLUMNS) {
                $matches++;
            }
        }

        return $matches;
    }
}
