<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('amazon_settlement_reports')) {
            return;
        }

        Schema::create('amazon_settlement_reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_id', 64)->unique();
            $table->string('settlement_id', 64)->nullable()->index();
            $table->string('marketplace_id', 32);
            $table->string('currency', 10)->default('INR');
            $table->timestamp('settlement_start_at')->nullable();
            $table->timestamp('settlement_end_at')->nullable();
            $table->timestamp('deposit_at')->nullable();
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('gross_sales', 14, 2)->default(0);
            $table->decimal('amazon_fees', 14, 2)->default(0);
            $table->decimal('refunds_amount', 14, 2)->default(0);
            $table->decimal('ads_amount', 14, 2)->default(0);
            $table->decimal('tcs_tds_amount', 14, 2)->default(0);
            $table->decimal('reimbursements_amount', 14, 2)->default(0);
            $table->decimal('other_adjustments', 14, 2)->default(0);
            $table->unsignedInteger('line_count')->default(0);
            $table->string('raw_report_document_id', 128)->nullable();
            $table->string('sync_status', 32)->default('synced');
            $table->text('sync_error')->nullable();
            $table->timestamp('bank_reconciled_at')->nullable();
            $table->string('bank_reference', 128)->nullable();
            $table->foreignId('bank_reconciled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('amazon_settlement_reports');
    }
};
