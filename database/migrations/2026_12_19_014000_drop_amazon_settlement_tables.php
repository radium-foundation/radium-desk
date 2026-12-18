<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * P2: Retire unused Amazon settlement tables after removing the SP-API reconciliation module.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('amazon_settlement_lines');
        Schema::dropIfExists('amazon_settlement_reports');
    }

    public function down(): void
    {
        // Tables intentionally retired; recreate only from historical migrations if ever needed.
    }
};