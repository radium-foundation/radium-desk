<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_suppressions', function (Blueprint $table) {
            $table->id();
            $table->string('email', 191)->unique();
            $table->string('reason', 64);
            $table->text('diagnostic')->nullable();
            $table->string('source', 64);
            $table->timestamp('suppressed_at');
            $table->timestamp('released_at')->nullable();
            $table->unsignedBigInteger('released_by')->nullable();
            $table->unsignedInteger('hit_count')->default(0);
            $table->timestamp('last_blocked_at')->nullable();
            $table->timestamps();

            $table->index(['released_at', 'email'], 'email_suppressions_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_suppressions');
    }
};