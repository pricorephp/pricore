<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mirrors', function (Blueprint $table) {
            $table->uuid('current_sync_uuid')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mirrors', function (Blueprint $table) {
            $table->dropColumn('current_sync_uuid');
        });
    }
};
