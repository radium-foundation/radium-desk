<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('central_wallet_manual_credit_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('credit_type', 32)->default('cash_balance')->index();
            $table->string('customer_email', 191)->index();
            $table->string('customer_phone', 32)->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('reason_category', 64);
            $table->text('reason_note');
            $table->string('business_reference', 191)->nullable();
            $table->string('status', 32)->index();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('central_customer_id', 36)->nullable();
            $table->string('central_wallet_id', 36)->nullable();
            $table->unsignedBigInteger('ledger_entry_id')->nullable();
            $table->string('idempotency_key', 191)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('central_wallet_manual_credit_requests');
    }
};
