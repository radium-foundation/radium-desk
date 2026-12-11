<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_book_entries')) {
            Schema::table('cash_book_entries', function (Blueprint $table): void {
                if (! Schema::hasColumn('cash_book_entries', 'receipt_path')) {
                    $table->string('receipt_path')->nullable()->after('remark');
                }
                if (! Schema::hasColumn('cash_book_entries', 'receipt_disk')) {
                    $table->string('receipt_disk', 20)->nullable()->after('receipt_path');
                }
                if (! Schema::hasColumn('cash_book_entries', 'status')) {
                    $table->string('status', 20)->default('posted')->after('receipt_disk');
                }
                if (! Schema::hasColumn('cash_book_entries', 'approved_by')) {
                    $table->unsignedBigInteger('approved_by')->nullable()->after('status');
                }
                if (! Schema::hasColumn('cash_book_entries', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('cash_book_entries', 'rejected_reason')) {
                    $table->string('rejected_reason', 500)->nullable()->after('approved_at');
                }
            });
        }

        if (! Schema::hasTable('cash_book_handovers')) {
            Schema::create('cash_book_handovers', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
                $table->decimal('amount', 12, 2);
                $table->date('handover_date');
                $table->string('remark')->nullable();
                $table->string('status', 20)->default('pending');
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamps();

                $table->index(['from_user_id', 'status']);
                $table->index(['to_user_id', 'status']);
            });
        }

        if (! Schema::hasTable('cash_daily_closings')) {
            Schema::create('cash_daily_closings', function (Blueprint $table): void {
                $table->id();
                $table->date('closing_date')->unique();
                $table->decimal('expected_cash', 12, 2);
                $table->decimal('actual_cash', 12, 2);
                $table->decimal('variance', 12, 2);
                $table->text('notes')->nullable();
                $table->foreignId('closed_by')->constrained('users')->cascadeOnDelete();
                $table->timestamp('closed_at');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cash_daily_closings')) {
            Schema::dropIfExists('cash_daily_closings');
        }

        if (Schema::hasTable('cash_book_handovers')) {
            Schema::dropIfExists('cash_book_handovers');
        }

        if (Schema::hasTable('cash_book_entries')) {
            Schema::table('cash_book_entries', function (Blueprint $table): void {
                foreach ([
                    'receipt_path',
                    'receipt_disk',
                    'status',
                    'approved_by',
                    'approved_at',
                    'rejected_reason',
                ] as $column) {
                    if (Schema::hasColumn('cash_book_entries', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};