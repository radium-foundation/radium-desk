<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upi_payment_requests', function (Blueprint $table) {
            $table->id();
            $table->string('public_ref', 32);
            $table->string('tr', 64);
            $table->string('status', 24);
            $table->foreignId('finance_bank_account_id')->constrained('finance_bank_accounts');
            $table->foreignId('upi_profile_id')->constrained('finance_bank_account_upi_profiles');
            $table->string('vpa_snapshot', 128);
            $table->string('payee_name_snapshot', 160);
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('INR');
            $table->string('upi_uri', 512);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('customer_name', 160);
            $table->string('customer_phone', 20);
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->string('sent_via', 32)->nullable();
            $table->string('whatsapp_message_id', 128)->nullable();
            $table->string('utr', 64)->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('bank_checked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->unique('public_ref', 'upi_pay_req_public_ref_uq');
            $table->unique('tr', 'upi_pay_req_tr_uq');
            $table->unique('utr', 'upi_pay_req_utr_uq');
            $table->index(['status', 'created_at'], 'upi_pay_req_status_created_idx');
            $table->index(['customer_phone', 'created_at'], 'upi_pay_req_phone_created_idx');
            $table->index(['order_id', 'status'], 'upi_pay_req_order_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upi_payment_requests');
    }
};
