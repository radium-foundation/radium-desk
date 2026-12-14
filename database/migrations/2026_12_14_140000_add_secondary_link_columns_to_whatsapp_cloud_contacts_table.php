<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_cloud_contacts', function (Blueprint $table) {
            $table->string('linked_order_id', 64)->nullable()->index();
            $table->string('linked_customer_phone', 32)->nullable()->index();
            $table->unsignedBigInteger('linked_incident_id')->nullable()->index();
            $table->foreignId('linked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('linked_at')->nullable();
            $table->boolean('auto_link_suppressed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_cloud_contacts', function (Blueprint $table) {
            $table->dropForeign(['linked_by_user_id']);
            $table->dropColumn([
                'linked_order_id',
                'linked_customer_phone',
                'linked_incident_id',
                'linked_by_user_id',
                'linked_at',
                'auto_link_suppressed',
            ]);
        });
    }
};