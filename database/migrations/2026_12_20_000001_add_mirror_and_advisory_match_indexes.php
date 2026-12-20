<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL and SQLite do not index foreign keys on their own; these columns
 * are filtered on for every package list and security overview.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->index('mirror_uuid');
        });

        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->index('package_version_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropIndex(['mirror_uuid']);
        });

        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->dropIndex(['package_version_uuid']);
        });
    }
};
