<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_sale_place_of_supply_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('inventory_sale_id')->constrained('inventory_sales')->cascadeOnDelete();
            $table->string('sale_no', 40);
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('previous_place_of_supply_state', 64)->nullable();
            $table->string('new_place_of_supply_state', 64);
            $table->text('reason');
            $table->boolean('tax_classification_changed')->default(false);
            $table->timestamp('tax_review_acknowledged_at')->nullable();
            $table->foreignId('tax_review_acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 64)->default('place_of_supply_corrected');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_sale_place_of_supply_corrections');
    }
};
