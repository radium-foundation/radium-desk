<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_customer_requested_serial_exchanges', function (Blueprint $table): void {
            $table->string('returned_unit_condition', 32)
                ->nullable()
                ->after('exchange_reason');
        });
    }

    public function down(): void
    {
        Schema::table('pos_customer_requested_serial_exchanges', function (Blueprint $table): void {
            $table->dropColumn('returned_unit_condition');
        });
    }
};
