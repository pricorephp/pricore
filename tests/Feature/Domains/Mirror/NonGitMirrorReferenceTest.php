<?php

use App\Domains\Mirror\Jobs\SyncMirrorVersionJob;
use App\Domains\Repository\Contracts\Enums\RepositorySyncStatus;
use App\Models\AccessToken;
use App\Models\Mirror;
use App\Models\Organization;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');

    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->mirror = Mirror::factory()->withLazyDist()->create([
        'organization_uuid' => $this->organization->uuid,
        'url' => 'https://wp.example.com',
        'sync_status' => RepositorySyncStatus::Pending,
    ]);

    $this->source = [
        'type' => 'svn',
        'url' => 'https://plugins.svn.example.com/akismet/',
        'reference' => 'tags/5.0.0',
    ];

    $source = $this->source;

    Http::fake(function (Request $request) use ($source) {
        if (str_contains($request->url(), 'packages.json')) {
            return Http::response([
                'packages' => [
                    'wp-plugin/akismet' => [
                        '5.0.0' => [
                            'name' => 'wp-plugin/akismet',
                            'version' => '5.0.0',
                            'type' => 'wordpress-plugin',
                            'dist' => ['type' => 'zip', 'url' => 'https://downloads.example.com/akismet.5.0.0.zip'],
                            'source' => $source,
                        ],
                    ],
                ],
            ]);
        }

        return Http::response('zip-contents');
    });

    $plainToken = Str::random(64);
    AccessToken::factory()->withPlainToken($plainToken)->neverExpires()->forOrganization($this->organization)->create();
    $this->composerHeaders = ['Authorization' => "Bearer {$plainToken}"];
});

it('serves versions of registries that are not backed by Git', function () {
    SyncMirrorVersionJob::dispatchSync($this->mirror, 'wp-plugin/akismet', '5.0.0');

    $version = $this->withHeaders($this->composerHeaders)
        ->getJson('/acme/p2/wp-plugin/akismet.json')
        ->assertOk()
        ->json('packages')['wp-plugin/akismet'][0];

    $reference = sha1('tags/5.0.0');

    expect($version['version'])->toBe('5.0.0')
        ->and($version['source'])->toEqual($this->source)
        ->and($version['dist']['url'])->toBe(url("/acme/dists/wp-plugin/akismet/5.0.0/{$reference}.zip"));

    $this->withHeaders($this->composerHeaders)
        ->get("/acme/dists/wp-plugin/akismet/5.0.0/{$reference}.zip")
        ->assertOk()
        ->assertStreamedContent('zip-contents');
});
