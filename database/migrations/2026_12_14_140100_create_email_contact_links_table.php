<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_contact_links', function (Blueprint $table) {
            $table->id();
            $table->string('sender_email', 191)->unique();
            $table->string('linked_order_id', 64)->nullable()->index();
            $table->string('linked_customer_email', 191)->nullable();
            $table->string('linked_customer_phone', 32)->nullable();
            $table->unsignedBigInteger('linked_incident_id')->nullable()->index();
            $table->foreignId('linked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->boolean('auto_link_suppressed')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_contact_links');
    }
};