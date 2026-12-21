<?php

use App\Domains\Mirror\Actions\ImportMirrorPackageAction;
use App\Domains\Mirror\Jobs\RefreshMirrorPackageJob;
use App\Domains\Security\Jobs\ScanPackageVersionsJob;
use App\Models\Mirror;
use App\Models\Organization;
use App\Models\PackageVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([RefreshMirrorPackageJob::class, ScanPackageVersionsJob::class]);
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->mirror = Mirror::factory()->forOrganization($this->organization)->onDemand()->create([
        'url' => 'https://registry.example.test',
    ]);
    $this->headers = ['Authorization' => 'Bearer '.organizationAccessToken($this->organization)];
    $this->upstream = $upstream = (object) ['versions' => []];
    for ($i = 1; $i <= 100; $i++) {
        $upstream->versions["1.0.$i"] = [
            'name' => 'demo/pkg',
            'version' => "1.0.$i",
            'source' => ['reference' => "tags/1.0.$i"],
        ];
    }

    Http::fake([
        'registry.example.test/packages.json' => fn () => Http::response(['packages' => ['demo/pkg' => $upstream->versions]]),
    ]);

    $this->import = app(ImportMirrorPackageAction::class);
    $this->refresh = fn () => $this->import->handle($this->mirror, 'demo/pkg');
    $this->package = ($this->refresh)();
    $this->lastModified = $this->withHeaders($this->headers)->getJson('/acme/p2/demo/pkg.json')->assertOk()->headers->get('Last-Modified');
    $this->travel(11)->minutes(); // Expire the upstream root cache.
});

it('checks all unchanged versions in one query and preserves the Composer validator', function () {
    DB::enableQueryLog();
    $refreshed = ($this->refresh)();
    $log = DB::getQueryLog();
    DB::disableQueryLog();

    expect($log)->toHaveCount(2)
        ->and($refreshed->updated_at->equalTo($this->package->updated_at))->toBeTrue();
    Queue::assertPushed(ScanPackageVersionsJob::class, 1);

    $this->withHeaders([...$this->headers, 'If-Modified-Since' => $this->lastModified])
        ->getJson('/acme/p2/demo/pkg.json')->assertStatus(304);
});

it('invalidates cached metadata for a deletion with no new or changed versions', function () {
    unset($this->upstream->versions['1.0.60']);
    ($this->refresh)();

    expect(PackageVersion::where('version', '1.0.60')->exists())->toBeFalse();
    Queue::assertPushed(ScanPackageVersionsJob::class, 1);

    $this->withHeaders([...$this->headers, 'If-Modified-Since' => $this->lastModified])
        ->getJson('/acme/p2/demo/pkg.json')->assertOk()->assertJsonCount(99, 'packages.demo/pkg');
});

it('still writes a moved reference and serves the new metadata', function () {
    $this->upstream->versions['1.0.1']['source']['reference'] = 'abcd';
    ($this->refresh)();

    expect(PackageVersion::where('version', '1.0.1')->sole()->source_reference)->toBe('abcd');
    Queue::assertPushed(ScanPackageVersionsJob::class, 2);
    $this->withHeaders([...$this->headers, 'If-Modified-Since' => $this->lastModified])
        ->getJson('/acme/p2/demo/pkg.json')->assertOk();
});

it('skips scans when security audits have been disabled since the import', function () {
    $this->organization->update(['security_audits_enabled' => false]);
    $this->upstream->versions['1.0.1']['source']['reference'] = 'abcd';
    ($this->refresh)();

    expect(PackageVersion::where('version', '1.0.1')->sole()->source_reference)->toBe('abcd');
    Queue::assertPushed(ScanPackageVersionsJob::class, 1);
});
