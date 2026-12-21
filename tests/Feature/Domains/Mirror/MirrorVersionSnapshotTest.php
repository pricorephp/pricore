<?php

use App\Domains\Mirror\Jobs\CompleteMirrorSyncBatchJob;
use App\Domains\Mirror\Jobs\SyncMirrorJob;
use App\Domains\Mirror\Jobs\SyncMirrorVersionJob;
use App\Models\Mirror;
use App\Models\PackageVersion;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->mirror = Mirror::factory()->withoutDist()->create(['url' => 'https://registry.example.test']);
    $this->upstream = $upstream = (object) ['reference' => 'aaaa', 'count' => 1, 'description' => 'demo'];
    Http::fake(function (Request $request) use ($upstream) {
        if (str_ends_with($request->url(), '/packages.json')) {
            return Http::response(['metadata-url' => 'p2/%package%.json', 'available-packages' => ['demo/pkg']]);
        }

        if (str_ends_with($request->url(), '/demo/pkg~dev.json')) {
            return Http::response('', 404);
        }

        if (str_ends_with($request->url(), '/demo/pkg.json')) {
            $versions = [];
            for ($i = 1; $i <= $upstream->count; $i++) {
                $versions[] = [
                    'name' => 'demo/pkg',
                    'version' => "1.0.{$i}",
                    'description' => $upstream->description,
                    'source' => ['reference' => $upstream->reference],
                ];
            }

            return Http::response(['packages' => ['demo/pkg' => $versions]]);
        }

        throw new RuntimeException("Unexpected URL {$request->url()}");
    });
});

it('syncs a hundred versions with one root and two metadata requests', function () {
    $this->upstream->count = 100;
    SyncMirrorJob::dispatchSync($this->mirror);

    Http::assertSentCount(3);
    expect(PackageVersion::count())->toBe(100)
        ->and(PackageVersion::where('version', '1.0.100')->sole()->composer_json['description'])->toBe('demo');
});

it('falls back to fresh metadata on cache loss, expiry or oversized versions', function (string $reason) {
    Bus::fake(SyncMirrorVersionJob::class);
    if ($reason === 'size') {
        $this->upstream->description = str_repeat('x', 65536);
    }

    SyncMirrorJob::dispatchSync($this->mirror);
    $job = Bus::batched(fn () => true)->sole()->jobs->sole();

    if ($reason === 'expiry') {
        $this->travel(31)->minutes();
    } elseif ($reason === 'eviction') {
        Cache::flush();
    }

    $this->upstream->reference = 'bbbb';
    app()->call([$job, 'handle']);
    expect(PackageVersion::sole()->source_reference)->toBe('bbbb');
    Http::assertSentCount(6);
})->with(['eviction', 'expiry', 'size']);

it('does not let a delayed version job or retry undo a newer full sync', function (bool $evicted) {
    Bus::fake(SyncMirrorVersionJob::class);
    SyncMirrorJob::dispatchSync($this->mirror);
    $older = Bus::batched(fn () => true)->sole()->jobs->sole();
    app()->call([$older, 'handle']);

    $this->upstream->reference = 'bbbb';
    SyncMirrorJob::dispatchSync($this->mirror);
    $newer = Bus::batched(fn () => true)->last()->jobs->sole();
    app()->call([$newer, 'handle']);

    $this->upstream->reference = 'cccc';
    if ($evicted) {
        Cache::flush();
    }
    app()->call([$older, 'handle']);
    expect(PackageVersion::sole()->source_reference)->toBe('bbbb');
})->with([false, true]);

it('does not publish an older batch status after a new sync starts', function () {
    Bus::fake(SyncMirrorVersionJob::class);
    SyncMirrorJob::dispatchSync($this->mirror);
    $first = $this->mirror->syncLogs()->sole();
    SyncMirrorJob::dispatchSync($this->mirror);
    $this->mirror->update(['sync_status' => 'pending']);

    app()->call([new CompleteMirrorSyncBatchJob($first->uuid, $this->mirror->uuid, $first->batch_id), 'handle']);

    expect($first->refresh()->completed_at)->not->toBeNull()
        ->and($this->mirror->refresh()->sync_status->value)->toBe('pending');
});
