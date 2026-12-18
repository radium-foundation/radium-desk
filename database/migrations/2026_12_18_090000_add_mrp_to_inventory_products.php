<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_products') && ! Schema::hasColumn('inventory_products', 'mrp')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->decimal('mrp', 10, 2)->nullable()->after('unit_price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_products') && Schema::hasColumn('inventory_products', 'mrp')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->dropColumn('mrp');
            });
        }
    }
};
