<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_case_closure_attributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incident_id')->constrained('incidents')->cascadeOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_class', 16);
            $table->string('source', 64);
            $table->string('rule_code', 64)->nullable();
            $table->foreignId('missed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('close_outcome_id')->nullable()->constrained('service_case_close_outcomes')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['incident_id', 'closed_at']);
            $table->index(['source', 'closed_at']);
            $table->index(['missed_by_user_id', 'source', 'closed_at'], 'sc_closure_attr_missed_source_closed_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_case_closure_attributions');
    }
};
