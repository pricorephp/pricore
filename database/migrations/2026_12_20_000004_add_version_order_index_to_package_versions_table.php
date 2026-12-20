<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Covers the columns of the semantic version order, so ranking the versions
 * of many packages reads this index instead of the wide version rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->index(['package_uuid', 'normalized_version', 'released_at', 'version'], 'package_versions_version_order_index');
        });
    }

    public function down(): void
    {
        Schema::table('package_versions', function (Blueprint $table) {
            $table->dropIndex('package_versions_version_order_index');
        });
    }
};
