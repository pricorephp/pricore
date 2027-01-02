<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repositories', function (Blueprint $table) {
            $table->boolean('provides_packages')->default(true);
        });

        Schema::create('projects', function (Blueprint $table) {
            $table->uuid()->primary();
            $table->foreignUuid('organization_uuid')->constrained('organizations', 'uuid')->cascadeOnDelete();
            $table->foreignUuid('repository_uuid')->constrained('repositories', 'uuid')->cascadeOnDelete();
            $table->string('name');
            $table->string('path')->default('');
            $table->string('branch')->nullable();
            $table->string('synced_branch')->nullable();
            $table->string('sync_status');
            $table->text('sync_error')->nullable();
            $table->string('content_hash', 64)->nullable();
            $table->string('lock_commit', 64)->nullable();
            $table->timestamp('lock_changed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['repository_uuid', 'path']);
            $table->index(['organization_uuid', 'name']);
        });

        Schema::create('project_packages', function (Blueprint $table) {
            $table->uuid()->primary();
            $table->foreignUuid('project_uuid')->constrained('projects', 'uuid')->cascadeOnDelete();
            $table->string('name');
            $table->string('version');
            $table->string('normalized_version');
            $table->boolean('is_dev')->default(false);
            $table->text('root_constraint')->nullable();
            $table->boolean('is_root_dev')->default(false);
            $table->json('dependency_path');
            $table->json('requirements');
            $table->string('abandoned')->nullable();
            $table->string('resolution')->nullable();
            $table->string('fixed_in')->nullable();
            $table->json('blockers')->nullable();
            $table->boolean('is_malware')->default(false);

            $table->unique(['project_uuid', 'name']);
            $table->index('name');
        });

        Schema::create('project_package_advisories', function (Blueprint $table) {
            $table->foreignUuid('project_package_uuid')->constrained('project_packages', 'uuid')->cascadeOnDelete();
            $table->foreignUuid('security_advisory_uuid')->constrained('security_advisories', 'uuid')->cascadeOnDelete();

            $table->primary(['project_package_uuid', 'security_advisory_uuid'], 'project_package_advisories_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_package_advisories');
        Schema::dropIfExists('project_packages');
        Schema::dropIfExists('projects');

        Schema::table('repositories', function (Blueprint $table) {
            $table->dropColumn('provides_packages');
        });
    }
};
