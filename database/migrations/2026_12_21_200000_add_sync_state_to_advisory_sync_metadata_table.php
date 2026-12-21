<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advisory_sync_metadata', function (Blueprint $table) {
            $table->timestamp('last_full_sync_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->boolean('scan_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('advisory_sync_metadata', function (Blueprint $table) {
            $table->dropColumn(['last_full_sync_at', 'last_failed_at', 'scan_pending']);
        });
    }
};
