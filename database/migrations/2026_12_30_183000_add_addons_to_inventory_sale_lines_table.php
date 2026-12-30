<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_sale_lines') && ! Schema::hasColumn('inventory_sale_lines', 'addons')) {
            Schema::table('inventory_sale_lines', function (Blueprint $table): void {
                $table->json('addons')->nullable()->after('variant_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_sale_lines') && Schema::hasColumn('inventory_sale_lines', 'addons')) {
            Schema::table('inventory_sale_lines', function (Blueprint $table): void {
                $table->dropColumn('addons');
            });
        }
    }
};
