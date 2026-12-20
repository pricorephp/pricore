<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->timestamp('vulnerabilities_notified_at')->nullable();
        });

        // Matches found before this column existed were already notified.
        DB::table('organizations')->update(['vulnerabilities_notified_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('vulnerabilities_notified_at');
        });
    }
};
