<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL and SQLite do not index foreign keys on their own; these columns
 * are filtered on for every package list and security overview. MySQL and
 * MariaDB already index them, and could drop that index in favour of this
 * one, which down() could then not remove.
 */
return new class extends Migration
{
    public function up(): void
    {
        if ($this->foreignKeysAreIndexed()) {
            return;
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->index('mirror_uuid');
        });

        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->index('package_version_uuid');
        });
    }

    public function down(): void
    {
        if ($this->foreignKeysAreIndexed()) {
            return;
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->dropIndex(['mirror_uuid']);
        });

        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->dropIndex(['package_version_uuid']);
        });
    }

    protected function foreignKeysAreIndexed(): bool
    {
        return in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
