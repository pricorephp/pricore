<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->uuid('pending_scan_uuid')->nullable();
            $table->index(['package_uuid', 'pending_scan_uuid'], 'package_versions_pending_scan_index');
        });
    }

    public function down(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->dropIndex('package_versions_pending_scan_index');
            $table->dropColumn('pending_scan_uuid');
        });
    }
};
