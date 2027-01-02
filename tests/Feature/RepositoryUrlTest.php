<?php

use App\Domains\Mcp\Servers\PricoreServer;
use App\Domains\Mcp\Tools\GetPackageTool;
use App\Domains\Mcp\Tools\ListRepositoriesTool;
use App\Domains\Mcp\Tools\SyncRepositoryTool;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Domains\Repository\Services\GitProviders\GenericGitProvider;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

const URL_WITH_CREDENTIALS = 'https://example-user:example-password@git.example.com/acme/demo.git';
const URL_WITHOUT_CREDENTIALS = 'https://git.example.com/acme/demo.git';

beforeEach(function () {
    Queue::fake();

    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->addMember = function (OrganizationRole $role): User {
        $user = User::factory()->create();
        $this->organization->members()->attach($user->uuid, ['role' => $role->value, 'uuid' => (string) Str::uuid()]);

        return $user;
    };
    $this->viewer = ($this->addMember)(OrganizationRole::Viewer);

    $this->repository = Repository::factory()->forOrganization($this->organization)->create([
        'name' => 'demo',
        'provider' => 'git',
        'repo_identifier' => URL_WITH_CREDENTIALS,
    ]);
    $this->package = Package::factory()
        ->forOrganization($this->organization)
        ->forRepository($this->repository)
        ->create(['name' => 'acme/demo', 'updated_at' => now()->subDay()]);
    $this->version = PackageVersion::factory()->forPackage($this->package)->create([
        'version' => '1.0.0',
        'normalized_version' => '1.0.0.0',
        'source_reference' => str_repeat('a', 40),
        'source_url' => URL_WITH_CREDENTIALS,
        'updated_at' => now()->subHour(),
    ]);

    // A row written without going through the model
    $this->storeLegacySourceUrl = fn () => DB::table('package_versions')
        ->where('uuid', $this->version->uuid)
        ->update(['source_url' => URL_WITH_CREDENTIALS]);

    $this->assertNoCredentials = function (TestResponse $response): void {
        $content = stripslashes(html_entity_decode((string) $response->assertOk()->getContent()));

        expect($content)->toContain('git.example.com/acme/demo')
            ->not->toContain('example-password')
            ->not->toContain('example-user');
    };
});

it('strips credentials from a URL', function (string $url, string $expected) {
    expect(GenericGitProvider::stripUrlCredentials($url))->toBe($expected);
})->with([
    'username and password' => [URL_WITH_CREDENTIALS, URL_WITHOUT_CREDENTIALS],
    'token as username' => ['https://token@git.example.com/acme/demo.git', URL_WITHOUT_CREDENTIALS],
    'uppercase scheme and port' => ['HTTP://a:b@git.example.com:8081/x.git', 'HTTP://git.example.com:8081/x.git'],
    'special characters in the password' => ['https://a:p@s #?s@git.example.com/acme/demo.git', URL_WITHOUT_CREDENTIALS],
    'ssh password' => ['ssh://git:secret@git.example.com:22/x.git', 'ssh://git@git.example.com:22/x.git'],
    'ssh user' => ['ssh://git@git.example.com:22/x.git', 'ssh://git@git.example.com:22/x.git'],
    'scp-style' => ['git@git.example.com:acme/demo.git', 'git@git.example.com:acme/demo.git'],
    'at sign in the path' => ['https://git.example.com/@acme/demo.git', 'https://git.example.com/@acme/demo.git'],
    'slug' => ['acme/demo', 'acme/demo'],
]);

it('keeps credentials out of Composer metadata', function () {
    ($this->storeLegacySourceUrl)();

    $token = personalAccessToken($this->viewer, [TokenScope::Composer]);

    $response = $this->withToken($token)->getJson('/acme/p2/acme/demo.json');

    ($this->assertNoCredentials)($response);
    expect($response->json('packages')['acme/demo'][0]['source']['url'])->toBe(URL_WITHOUT_CREDENTIALS);
});

it('keeps credentials out of anonymous Composer metadata', function () {
    ($this->storeLegacySourceUrl)();
    $this->organization->forceFill(['anonymous_access_enabled' => true])->save();

    ($this->assertNoCredentials)($this->getJson('/acme/p2/acme/demo.json'));
});

it('keeps credentials out of the REST API', function () {
    ($this->storeLegacySourceUrl)();

    $this->withToken(personalAccessToken($this->viewer));
    $base = '/api/v1/organizations/acme';

    foreach ([
        'repositories',
        "repositories/{$this->repository->uuid}",
        'packages',
        "packages/{$this->package->uuid}",
        "packages/{$this->package->uuid}/versions",
    ] as $path) {
        ($this->assertNoCredentials)($this->getJson("{$base}/{$path}"));
    }
});

it('keeps credentials out of the web pages', function () {
    ($this->storeLegacySourceUrl)();

    $this->actingAs($this->viewer);

    foreach ([
        '',
        '/repositories',
        "/repositories/{$this->repository->uuid}",
        '/packages',
        "/packages/{$this->package->uuid}",
    ] as $path) {
        ($this->assertNoCredentials)($this->get("/organizations/acme{$path}"));
    }
});

it('keeps credentials out of the MCP tools', function () {
    PricoreServer::actingAs($this->viewer)
        ->tool(ListRepositoriesTool::class, ['organization' => 'acme'])
        ->assertOk()
        ->assertSee('git.example.com')
        ->assertDontSee('example-password');

    PricoreServer::actingAs($this->viewer)
        ->tool(GetPackageTool::class, ['organization' => 'acme', 'package' => 'acme/demo'])
        ->assertOk()
        ->assertSee('git.example.com')
        ->assertDontSee('example-password');
});

it('syncs a repository by the identifier the MCP server lists', function () {
    PricoreServer::actingAs(($this->addMember)(OrganizationRole::Admin))
        ->tool(SyncRepositoryTool::class, ['organization' => 'acme', 'repository' => URL_WITHOUT_CREDENTIALS])
        ->assertOk();

    Queue::assertPushed(SyncRepositoryJob::class, fn (SyncRepositoryJob $job) => $job->repository->is($this->repository));
});

it('stores versions without credentials and keeps them for syncing', function () {
    expect(DB::table('package_versions')->value('source_url'))->toBe(URL_WITHOUT_CREDENTIALS)
        ->and($this->repository->fresh()->repo_identifier)->toBe(URL_WITH_CREDENTIALS);
});

it('cleans stored source URLs and makes Composer clients refetch them', function () {
    baseUrlServedSinceLongAgo();
    ($this->storeLegacySourceUrl)();
    $untouched = PackageVersion::factory()->forPackage($this->package)->create([
        'version' => '1.1.0',
        'source_url' => 'ssh://git@git.example.com/acme/demo.git',
        'updated_at' => now()->subHour(),
    ]);
    $this->withToken(personalAccessToken($this->viewer, [TokenScope::Composer]));
    $lastModified = $this->getJson('/acme/p2/acme/demo.json')->assertOk()->headers->get('Last-Modified');
    $this->getJson('/acme/p2/acme/demo.json', ['If-Modified-Since' => $lastModified])->assertStatus(304);

    (require database_path('migrations/2027_01_02_000001_normalize_package_version_source_urls.php'))->up();

    expect(DB::table('package_versions')->where('uuid', $this->version->uuid)->value('source_url'))->toBe(URL_WITHOUT_CREDENTIALS)
        ->and($untouched->fresh()->updated_at->equalTo($untouched->updated_at->startOfSecond()))->toBeTrue();
    $this->getJson('/acme/p2/acme/demo.json', ['If-Modified-Since' => $lastModified])->assertOk();
});
