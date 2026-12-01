<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'inventory_sale_place_of_supply_corrections';

    private const FK_SALE = 'pos_pos_corr_sale_fk';

    private const FK_ACTOR = 'pos_pos_corr_actor_fk';

    private const FK_TAX_ACK = 'pos_pos_corr_tax_ack_fk';

    /**
     * @var array<string, string>
     */
    private const EXPECTED_COLUMN_TYPES = [
        'id' => 'bigint',
        'inventory_sale_id' => 'bigint',
        'sale_no' => 'varchar',
        'actor_user_id' => 'bigint',
        'previous_place_of_supply_state' => 'varchar',
        'new_place_of_supply_state' => 'varchar',
        'reason' => 'text',
        'tax_classification_changed' => 'tinyint',
        'tax_review_acknowledged_at' => 'timestamp',
        'tax_review_acknowledged_by' => 'bigint',
        'event_type' => 'varchar',
        'created_at' => 'timestamp',
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            $this->createCorrectionTable();

            return;
        }

        $this->recoverPartialCorrectionTable();
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            foreach ([self::FK_SALE, self::FK_ACTOR, self::FK_TAX_ACK] as $foreignKey) {
                if ($this->hasNamedForeignKey(self::TABLE, $foreignKey)) {
                    $table->dropForeign($foreignKey);
                }
            }
        });

        Schema::dropIfExists(self::TABLE);
    }

    private function createCorrectionTable(): void
    {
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

            $table->foreign('inventory_sale_id', self::FK_SALE)
                ->references('id')
                ->on('inventory_sales')
                ->cascadeOnDelete();
            $table->foreign('actor_user_id', self::FK_ACTOR)
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
            $table->foreign('tax_review_acknowledged_by', self::FK_TAX_ACK)
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    private function recoverPartialCorrectionTable(): void
    {
        $this->assertExpectedPartialSchema();

        $this->ensureForeignKey(
            self::TABLE,
            'inventory_sale_id',
            'inventory_sales',
            self::FK_SALE,
            'cascade',
        );
        $this->ensureForeignKey(
            self::TABLE,
            'actor_user_id',
            'users',
            self::FK_ACTOR,
            'cascade',
        );
        $this->ensureForeignKey(
            self::TABLE,
            'tax_review_acknowledged_by',
            'users',
            self::FK_TAX_ACK,
            'set null',
        );
    }

    private function assertExpectedPartialSchema(): void
    {
        foreach (self::EXPECTED_COLUMN_TYPES as $column => $expectedTypePrefix) {
            if (! Schema::hasColumn(self::TABLE, $column)) {
                throw new RuntimeException(
                    'Partial '.self::TABLE.' table is missing expected column '.$column.'.',
                );
            }

            $actualType = strtolower((string) Schema::getColumnType(self::TABLE, $column));
            if (! $this->columnTypeMatches($actualType, $expectedTypePrefix, $column)) {
                throw new RuntimeException(
                    'Partial '.self::TABLE.'.'.$column.' has incompatible type '.$actualType
                    .' (expected '.$expectedTypePrefix.').',
                );
            }
        }

        $saleNoLength = $this->stringColumnLength(self::TABLE, 'sale_no');
        if ($saleNoLength !== null && $saleNoLength < 40) {
            throw new RuntimeException(
                'Partial '.self::TABLE.'.sale_no length '.$saleNoLength.' is incompatible (expected at least 40).',
            );
        }

        $newPosLength = $this->stringColumnLength(self::TABLE, 'new_place_of_supply_state');
        if ($newPosLength !== null && $newPosLength < 64) {
            throw new RuntimeException(
                'Partial '.self::TABLE.'.new_place_of_supply_state length '.$newPosLength.' is incompatible (expected at least 64).',
            );
        }
    }

    private function columnTypeMatches(string $actualType, string $expectedTypePrefix, string $column): bool
    {
        if (str_starts_with($actualType, $expectedTypePrefix)) {
            return true;
        }

        if ($expectedTypePrefix === 'bigint' && in_array($actualType, ['integer', 'int'], true)) {
            return true;
        }

        if ($expectedTypePrefix === 'tinyint' && in_array($actualType, ['boolean', 'integer', 'int'], true)) {
            return true;
        }

        if ($expectedTypePrefix === 'varchar' && $actualType === 'string') {
            return true;
        }

        if ($expectedTypePrefix === 'timestamp' && in_array($actualType, ['datetime', 'date'], true)) {
            return true;
        }

        if ($column === 'reason' && in_array($actualType, ['text', 'string'], true)) {
            return true;
        }

        return false;
    }

    private function stringColumnLength(string $table, string $column): ?int
    {
        foreach (Schema::getColumns($table) as $definition) {
            if (($definition['name'] ?? null) !== $column) {
                continue;
            }

            $type = strtolower((string) ($definition['type_name'] ?? ''));

            return match ($type) {
                'varchar', 'string' => isset($definition['length']) ? (int) $definition['length'] : null,
                default => null,
            };
        }

        return null;
    }

    private function ensureForeignKey(
        string $table,
        string $column,
        string $foreignTable,
        string $constraintName,
        string $onDelete,
    ): void {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === [$column]) {
                if (($foreignKey['name'] ?? null) !== null && $foreignKey['name'] !== $constraintName) {
                    throw new RuntimeException(
                        $table.'.'.$column.' already has foreign key '.$foreignKey['name']
                        .' (expected '.$constraintName.').',
                    );
                }

                return;
            }
        }

        Schema::table($table, function (Blueprint $tableBlueprint) use ($column, $foreignTable, $constraintName, $onDelete): void {
            $foreign = $tableBlueprint->foreign($column, $constraintName)
                ->references('id')
                ->on($foreignTable);

            if ($onDelete === 'cascade') {
                $foreign->cascadeOnDelete();
            } elseif ($onDelete === 'set null') {
                $foreign->nullOnDelete();
            }
        });
    }

    private function hasNamedForeignKey(string $table, string $constraintName): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['name'] ?? null) === $constraintName) {
                return true;
            }
        }

        return false;
    }
};
