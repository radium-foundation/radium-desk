<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (! Schema::hasColumn('shipments', 'inventory_sale_id')) {
                $table->unsignedBigInteger('inventory_sale_id')->nullable()->after('hardware_fulfilment_id');
                $table->foreign('inventory_sale_id', 'shipments_inventory_sale_id_foreign')
                    ->references('id')
                    ->on('inventory_sales')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (Schema::hasColumn('shipments', 'inventory_sale_id')) {
                $table->dropForeign('shipments_inventory_sale_id_foreign');
                $table->dropIndex('shipments_inventory_sale_id_index');
                $table->dropColumn('inventory_sale_id');
            }
        });
    }
};