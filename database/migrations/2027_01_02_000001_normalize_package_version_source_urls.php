<?php

use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('package_versions')
            ->select(['uuid', 'source_url'])
            ->where('source_url', 'like', '%://%@%')
            ->chunkById(500, function ($versions): void {
                foreach ($versions as $version) {
                    $sourceUrl = GenericGitProvider::stripUrlCredentials($version->source_url);

                    if ($sourceUrl === $version->source_url) {
                        continue;
                    }

                    // Cached metadata and Composer's If-Modified-Since both follow
                    // updated_at; without a bump the old URL would still be used.
                    DB::table('package_versions')
                        ->where('uuid', $version->uuid)
                        ->update(['source_url' => $sourceUrl, 'updated_at' => now()]);
                }
            }, 'uuid');
    }

    public function down(): void
    {
        // Not reversible: the credentials are gone from these rows on purpose.
    }
};
