<?php

namespace Tests\Unit\Database;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class InventorySalePlaceOfSupplyCorrectionMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = '2026_12_01_120000_create_inventory_sale_place_of_supply_corrections_table';

    private const TABLE = 'inventory_sale_place_of_supply_corrections';

    /**
     * @var list<string>
     */
    private const SHORT_FK_NAMES = [
        'pos_pos_corr_sale_fk',
        'pos_pos_corr_actor_fk',
        'pos_pos_corr_tax_ack_fk',
    ];

    /**
     * @var list<string>
     */
    private const LONG_LARAVEL_FK_NAMES = [
        'inventory_sale_place_of_supply_corrections_inventory_sale_id_foreign',
        'inventory_sale_place_of_supply_corrections_tax_review_acknowledged_by_foreign',
    ];

    public function test_identifier_lengths_short_names_within_mysql_limit_and_defaults_exceed(): void
    {
        foreach (self::LONG_LARAVEL_FK_NAMES as $name) {
            $this->assertGreaterThan(64, strlen($name), $name);
        }

        $this->assertSame(
            64,
            strlen('inventory_sale_place_of_supply_corrections_actor_user_id_foreign'),
        );

        foreach (self::SHORT_FK_NAMES as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
    }

    public function test_case_a_fresh_install_creates_table_with_short_named_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasTable(self::TABLE));

        $this->assertForeignKey(
            self::TABLE,
            'inventory_sale_id',
            'inventory_sales',
            'pos_pos_corr_sale_fk',
            'cascade',
        );
        $this->assertForeignKey(
            self::TABLE,
            'actor_user_id',
            'users',
            'pos_pos_corr_actor_fk',
            'cascade',
        );
        $this->assertForeignKey(
            self::TABLE,
            'tax_review_acknowledged_by',
            'users',
            'pos_pos_corr_tax_ack_fk',
            'set null',
        );
    }

    public function test_case_a_fresh_install_down_drops_table_and_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasTable(self::TABLE));

        $this->runMigrationDown();

        $this->assertFalse(Schema::hasTable(self::TABLE));
    }

    public function test_case_b_partial_table_recovery_preserves_row_and_adds_foreign_keys(): void
    {
        $saleId = $this->seedInventorySale();
        $userId = $this->seedUser();

        $this->simulatePartialTableWithoutForeignKeys();

        $rowId = DB::table(self::TABLE)->insertGetId([
            'inventory_sale_id' => $saleId,
            'sale_no' => 'POS-PARTIAL-1',
            'actor_user_id' => $userId,
            'previous_place_of_supply_state' => null,
            'new_place_of_supply_state' => 'Chandigarh',
            'reason' => 'Audit reconciliation test',
            'tax_classification_changed' => 0,
            'tax_review_acknowledged_at' => null,
            'tax_review_acknowledged_by' => null,
            'event_type' => 'place_of_supply_corrected',
            'created_at' => now(),
        ]);

        $this->runMigrationUp();

        $row = DB::table(self::TABLE)->where('id', $rowId)->first();
        $this->assertNotNull($row);
        $this->assertSame('POS-PARTIAL-1', $row->sale_no);
        $this->assertSame('Chandigarh', $row->new_place_of_supply_state);

        $this->assertForeignKey(
            self::TABLE,
            'inventory_sale_id',
            'inventory_sales',
            'pos_pos_corr_sale_fk',
            'cascade',
        );
        $this->assertForeignKey(
            self::TABLE,
            'actor_user_id',
            'users',
            'pos_pos_corr_actor_fk',
            'cascade',
        );
        $this->assertForeignKey(
            self::TABLE,
            'tax_review_acknowledged_by',
            'users',
            'pos_pos_corr_tax_ack_fk',
            'set null',
        );
    }

    public function test_case_b_repeat_up_is_idempotent(): void
    {
        $this->simulatePartialTableWithoutForeignKeys();

        $this->runMigrationUp();
        $beforeForeignKeys = Schema::getForeignKeys(self::TABLE);

        $this->runMigrationUp();

        $this->assertSame($beforeForeignKeys, Schema::getForeignKeys(self::TABLE));
    }

    public function test_case_d_incompatible_partial_schema_fails_on_short_sale_no_column(): void
    {
        Schema::dropIfExists(self::TABLE);
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_sale_id');
            $table->string('sale_no', 8);
            $table->unsignedBigInteger('actor_user_id');
            $table->string('previous_place_of_supply_state', 64)->nullable();
            $table->string('new_place_of_supply_state', 64);
            $table->text('reason');
            $table->boolean('tax_classification_changed')->default(false);
            $table->timestamp('tax_review_acknowledged_at')->nullable();
            $table->unsignedBigInteger('tax_review_acknowledged_by')->nullable();
            $table->string('event_type', 64)->default('place_of_supply_corrected');
            $table->timestamp('created_at')->useCurrent();
        });

        try {
            $this->runMigrationUp();
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('sale_no', $exception->getMessage());

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite schema introspection does not expose varchar lengths for this conflict case.');
        }

        $this->fail('Expected migration recovery to reject incompatible partial schema.');
    }

    public function test_case_d_missing_column_fails_explicitly(): void
    {
        $this->simulatePartialTableWithoutForeignKeys();
        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn('reason');
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing expected column reason');

        $this->runMigrationUp();
    }

    private function simulatePartialTableWithoutForeignKeys(): void
    {
        Schema::dropIfExists(self::TABLE);
        DB::table('migrations')->where('migration', self::MIGRATION)->delete();

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('inventory_sale_id');
            $table->string('sale_no', 40);
            $table->unsignedBigInteger('actor_user_id');
            $table->string('previous_place_of_supply_state', 64)->nullable();
            $table->string('new_place_of_supply_state', 64);
            $table->text('reason');
            $table->boolean('tax_classification_changed')->default(false);
            $table->timestamp('tax_review_acknowledged_at')->nullable();
            $table->unsignedBigInteger('tax_review_acknowledged_by')->nullable();
            $table->string('event_type', 64)->default('place_of_supply_corrected');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    private function seedInventorySale(): int
    {
        $branchId = (int) DB::table('inventory_branches')->insertGetId([
            'code' => 'MIG-'.uniqid(),
            'name' => 'Migration Branch',
            'is_active' => 1,
            'invoice_sequence' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('inventory_sales')->insertGetId([
            'sale_no' => 'POS-MIG-'.uniqid(),
            'branch_id' => $branchId,
            'status' => 'completed',
            'subtotal' => 100,
            'discount' => 0,
            'tax' => 18,
            'total' => 118,
            'finance_handoff_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedUser(): int
    {
        return User::factory()->create()->id;
    }

    private function runMigrationUp(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $migration->up();
    }

    private function runMigrationDown(): void
    {
        $migration = require database_path('migrations/'.self::MIGRATION.'.php');
        $migration->down();
    }

    private function assertForeignKey(
        string $table,
        string $column,
        string $foreignTable,
        string $expectedName,
        string $expectedOnDelete,
    ): void {
        $foreign = collect(Schema::getForeignKeys($table))->first(
            fn (array $definition): bool => ($definition['columns'] ?? []) === [$column],
        );

        $this->assertIsArray($foreign, "Missing foreign key on {$table}.{$column}");
        $this->assertSame(['id'], $foreign['foreign_columns'] ?? null);
        $this->assertSame($foreignTable, $foreign['foreign_table'] ?? null);

        if (($foreign['name'] ?? null) !== null) {
            $this->assertSame($expectedName, $foreign['name']);
            $this->assertLessThanOrEqual(64, strlen((string) $foreign['name']));
        }

        $onDelete = $foreign['on_delete'] ?? $foreign['onDelete'] ?? null;
        $this->assertSame($expectedOnDelete, $onDelete);
    }
}
