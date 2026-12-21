<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_dismissals', function (Blueprint $table) {
            $table->uuid()->primary();
            $table->foreignUuid('package_uuid')->constrained('packages', 'uuid')->cascadeOnDelete();
            $table->foreignUuid('security_advisory_uuid')->constrained('security_advisories', 'uuid')->cascadeOnDelete();
            // Empty when the package itself is vulnerable: a unique index
            // does not compare nulls.
            $table->string('dependency_name')->default('');
            $table->string('reason', 50);
            $table->text('note')->nullable();
            $table->foreignUuid('dismissed_by_uuid')->nullable()->constrained('users', 'uuid')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['package_uuid', 'security_advisory_uuid', 'dependency_name'], 'security_dismissal_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_dismissals');
    }
};
