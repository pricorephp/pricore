<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_downloads', function (Blueprint $table) {
            $table->index(['organization_uuid', 'downloaded_at', 'package_uuid'], 'downloads_organization_history');
        });
    }

    public function down(): void
    {
        Schema::table('package_downloads', function (Blueprint $table) {
            $table->dropIndex('downloads_organization_history');
        });
    }
};
