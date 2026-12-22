<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shipments') || ! Schema::hasColumn('shipments', 'commerce_order_id')) {
            return;
        }

        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropForeign(['commerce_order_id']);
            $table->dropUnique(['commerce_order_id']);
        });

        Schema::table('shipments', function (Blueprint $table): void {
            $table->unsignedBigInteger('commerce_order_id')->nullable()->change();
            $table->foreign('commerce_order_id')
                ->references('id')
                ->on('commerce_orders')
                ->nullOnDelete();
        });

        if (Schema::hasColumn('shipments', 'inventory_sale_id')) {
            Schema::table('shipments', function (Blueprint $table): void {
                $table->unique('inventory_sale_id');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        if (Schema::hasColumn('shipments', 'inventory_sale_id')) {
            Schema::table('shipments', function (Blueprint $table): void {
                $table->dropUnique(['inventory_sale_id']);
            });
        }

        Schema::table('shipments', function (Blueprint $table): void {
            $table->dropForeign(['commerce_order_id']);
        });

        Schema::table('shipments', function (Blueprint $table): void {
            $table->unsignedBigInteger('commerce_order_id')->nullable(false)->change();
            $table->foreign('commerce_order_id')
                ->references('id')
                ->on('commerce_orders')
                ->restrictOnDelete();
            $table->unique('commerce_order_id');
        });
    }
};