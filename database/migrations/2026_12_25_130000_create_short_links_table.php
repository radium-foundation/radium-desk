<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('short_links', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 120);
            $table->text('target_url');
            $table->char('target_url_hash', 64);
            $table->string('title', 255)->nullable();
            $table->string('source', 64)->nullable();
            $table->boolean('is_static')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('click_count')->default(0);
            $table->timestamp('last_clicked_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique('slug', 'short_links_slug_uq');
            $table->index('target_url_hash', 'short_links_target_url_hash_idx');
            $table->index('source', 'short_links_source_idx');
            $table->index('is_active', 'short_links_is_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('short_links');
    }
};
