<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('amazon_settlement_lines')) {
            return;
        }

        Schema::create('amazon_settlement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('amazon_settlement_report_id')
                ->constrained('amazon_settlement_reports')
                ->cascadeOnDelete();
            $table->string('settlement_id', 64)->index();
            $table->char('line_hash', 64)->unique();
            $table->string('transaction_type', 64)->nullable()->index();
            $table->string('order_id', 64)->nullable()->index();
            $table->string('merchant_order_id', 64)->nullable();
            $table->string('adjustment_id', 64)->nullable();
            $table->string('shipment_id', 64)->nullable();
            $table->string('marketplace_name', 64)->nullable();
            $table->string('amount_type', 64)->nullable();
            $table->string('amount_description', 128)->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->string('category', 32)->index();
            $table->timestamp('posted_at')->nullable()->index();
            $table->string('sku', 128)->nullable()->index();
            $table->integer('quantity_purchased')->nullable();
            $table->string('fulfillment_id', 32)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amazon_settlement_lines');
    }
};
