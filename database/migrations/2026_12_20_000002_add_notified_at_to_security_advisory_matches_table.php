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
            $table->timestamp('notified_at')->nullable();
        });

        // Matches found before this column existed were already notified.
        DB::table('security_advisory_matches')->update(['notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('security_advisory_matches', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
    }
};
