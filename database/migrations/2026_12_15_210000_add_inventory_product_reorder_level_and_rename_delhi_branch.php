<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_products') && ! Schema::hasColumn('inventory_products', 'reorder_level')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->unsignedInteger('reorder_level')->nullable()->after('unit_cost');
            });
        }

        if (Schema::hasTable('inventory_branches')) {
            DB::table('inventory_branches')
                ->where('code', 'DELHI-RETAIL')
                ->update(['name' => 'Delhi']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_branches')) {
            DB::table('inventory_branches')
                ->where('code', 'DELHI-RETAIL')
                ->where('name', 'Delhi')
                ->update(['name' => 'Delhi Retail']);
        }

        if (Schema::hasTable('inventory_products') && Schema::hasColumn('inventory_products', 'reorder_level')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->dropColumn('reorder_level');
            });
        }
    }
};
