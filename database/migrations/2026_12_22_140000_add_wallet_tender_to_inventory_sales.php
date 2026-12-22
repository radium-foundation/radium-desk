<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_sales')) {
            Schema::table('inventory_sales', function (Blueprint $table): void {
                if (! Schema::hasColumn('inventory_sales', 'wallet_amount')) {
                    $table->decimal('wallet_amount', 12, 2)->nullable()->after('payment_reference');
                }
                if (! Schema::hasColumn('inventory_sales', 'wallet_ledger_entry_id')) {
                    $table->unsignedBigInteger('wallet_ledger_entry_id')->nullable()->after('wallet_amount');
                }
            });
        }

        if (Schema::hasTable('finance_accounts')
            && ! DB::table('finance_accounts')->where('code', '2100')->exists()) {
            DB::table('finance_accounts')->insert([
                'code' => '2100',
                'name' => 'Radium Money Wallet Liability',
                'type' => 'liability',
                'is_system' => true,
                'is_active' => true,
                'description' => 'Customer Radium Money balances spent at POS',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_sales')) {
            Schema::table('inventory_sales', function (Blueprint $table): void {
                if (Schema::hasColumn('inventory_sales', 'wallet_ledger_entry_id')) {
                    $table->dropColumn('wallet_ledger_entry_id');
                }
                if (Schema::hasColumn('inventory_sales', 'wallet_amount')) {
                    $table->dropColumn('wallet_amount');
                }
            });
        }
    }
};
