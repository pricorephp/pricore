<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_advisory_matches', function (Blueprint $table) {
            // Existing matches count as before until they are scanned again.
            $table->string('exposure', 50)->default('affected');
            $table->text('fixed_in')->nullable();
        });

        // Makes the next advisory sync scan every package.
        DB::table('advisory_sync_metadata')->update(['scan_pending' => true]);
    }

    public function down(): void
    {
        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->dropColumn(['exposure', 'fixed_in']);
        });
    }
};
