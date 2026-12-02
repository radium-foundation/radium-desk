<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (! Schema::hasColumn('shipments', 'last_scan_activity')) {
                $table->text('last_scan_activity')->nullable()->after('provider_tracked_at');
            }
            if (! Schema::hasColumn('shipments', 'last_scan_location')) {
                $table->string('last_scan_location', 191)->nullable()->after('last_scan_activity');
            }
            if (! Schema::hasColumn('shipments', 'last_scan_at')) {
                $table->timestamp('last_scan_at')->nullable()->after('last_scan_location');
            }
            if (! Schema::hasColumn('shipments', 'provider_edd_at')) {
                $table->timestamp('provider_edd_at')->nullable()->after('last_scan_at');
            }
            if (! Schema::hasColumn('shipments', 'provider_delivered_at')) {
                $table->timestamp('provider_delivered_at')->nullable()->after('provider_edd_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            foreach ([
                'provider_delivered_at',
                'provider_edd_at',
                'last_scan_at',
                'last_scan_location',
                'last_scan_activity',
            ] as $column) {
                if (Schema::hasColumn('shipments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
