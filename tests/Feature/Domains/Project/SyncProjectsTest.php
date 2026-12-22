<?php

use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Events\ProjectUpdated;
use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Domains\Repository\Jobs\Middleware\ReleaseWhenRateLimited;
use App\Domains\Repository\Services\GitProviders\CachedGitProvider;
use App\Models\MalwareListing;
use App\Models\Organization;
use App\Models\Package;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\Repository;
use App\Models\SecurityAdvisory;
use App\Models\UserGitCredential;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    Event::fake([ProjectUpdated::class]);
    Http::preventStrayRequests();

    $this->organization = Organization::factory()->create();
    $this->repository = Repository::factory()->github()->forProjects()->withWebhook()->forOrganization($this->organization)->create([
        'name' => 'shop',
        'repo_identifier' => 'acme/shop',
    ]);
    $this->project = Project::factory()->pending()->for($this->repository)->for($this->organization)->create(['name' => 'shop']);
});

/**
 * @param  array<string, string>  $files  By path
 */
function fakeGitHubRepository(array $files, string $commit = 'c0ffee'): void
{
    Http::fake(function (Request $request) use ($files, $commit) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/repos/acme/shop' => Http::response(['default_branch' => 'main']),
            str_starts_with($path, '/repos/acme/shop/branches/') => rawurldecode(basename($path)) === 'gone'
                ? Http::response([], 404)
                : Http::response(['commit' => ['sha' => $commit]]),
            str_contains($path, '/git/trees/') => Http::response(['tree' => array_map(fn (string $file) => ['path' => $file, 'type' => 'blob'], array_keys($files))]),
            str_contains($path, '/contents/') => isset($files[$file = explode('/contents/', $path)[1]])
                ? Http::response(['type' => 'file', 'content' => base64_encode($files[$file]), 'encoding' => 'base64'])
                : Http::response([], 404),
            str_ends_with($path, '/commits') => Http::response([['sha' => 'abc123', 'commit' => ['committer' => ['date' => '2026-11-01T10:00:00Z']]]]),
            str_ends_with($path, '/hooks') => Http::response(['id' => 7], 201),
        };
    });
}

function lockFile(array $versions): string
{
    return json_encode([
        'packages' => array_map(fn (string $name, string $version) => ['name' => $name, 'version' => $version], array_keys($versions), $versions),
        'packages-dev' => [],
    ]);
}

it('reads the lock file and tells how to fix what is vulnerable', function () {
    SecurityAdvisory::factory()->create(['package_name' => 'Monolog/Monolog', 'affected_versions' => '>=2.0,<2.7']);
    SecurityAdvisory::factory()->create(['package_name' => 'monolog/monolog', 'affected_versions' => '<1.0']);
    fakeGitHubRepository([
        'composer.json' => '{"require": {"monolog/monolog": "^2.0", "psr/log": "^3.0"}}',
        'composer.lock' => lockFile(['monolog/monolog' => '2.6.0', 'psr/log' => '3.0.0']),
    ]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository, discover: true);

    $this->project->refresh();
    $monolog = $this->project->packages()->firstWhere('name', 'monolog/monolog');

    expect($this->project->sync_status)->toBe(ProjectSyncStatus::Ok)
        ->and($this->project->synced_branch)->toBe('main')
        ->and($this->project->lock_commit)->toBe('abc123')
        ->and($this->project->lock_changed_at->toDateString())->toBe('2026-11-01')
        ->and($this->project->packages()->count())->toBe(2)
        ->and($monolog->resolution)->toBe(PackageResolution::Update)
        ->and($monolog->fixed_in)->toBe('2.7.0')
        ->and($monolog->advisories)->toHaveCount(1)
        ->and($this->project->packages()->firstWhere('name', 'psr/log')->resolution)->toBeNull();

    Event::assertDispatched(ProjectUpdated::class);
});

it('only stores the packages again when the files changed', function () {
    fakeGitHubRepository(['composer.lock' => lockFile(['psr/log' => '3.0.0'])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);
    $uuid = ProjectPackage::sole()->uuid;
    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect(ProjectPackage::sole()->uuid)->toBe($uuid);
});

it('replaces the packages after a change', function () {
    $this->project->update(['content_hash' => 'old']);
    ProjectPackage::factory()->for($this->project)->create(['name' => 'old/package']);
    fakeGitHubRepository(['composer.lock' => lockFile(['psr/log' => '3.0.0'])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->packages()->pluck('name')->all())->toBe(['psr/log']);
});

it('makes a project of every lock file in a monorepo, except those of dependencies and tests', function () {
    fakeGitHubRepository([
        'apps/api/composer.lock' => lockFile(['a/api' => '1.0.0']),
        'apps/web/composer.lock' => lockFile(['a/web' => '1.0.0']),
        'apps/web/vendor/x/y/composer.lock' => lockFile([]),
        'tests/Fixtures/app/composer.lock' => lockFile([]),
        '.github/tools/composer.lock' => lockFile([]),
    ]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository, discover: true);

    $projects = $this->organization->projects()->orderBy('path')->get();

    expect($projects->pluck('path')->all())->toBe(['apps/api', 'apps/web'])
        ->and($projects->pluck('name')->all())->toBe(['shop/apps/api', 'shop/apps/web'])
        ->and($projects[0]->uuid)->toBe($this->project->uuid)
        ->and($projects[1]->packages()->pluck('name')->all())->toBe(['a/web']);
});

it('says when there is no lock file, and finds one that is added later', function () {
    fakeGitHubRepository(['composer.json' => '{}']);
    SyncRepositoryProjectsJob::dispatchSync($this->repository, discover: true);

    expect($this->project->refresh()->sync_status)->toBe(ProjectSyncStatus::MissingLockFile);

    Http::swap(new Factory);
    fakeGitHubRepository(['app/composer.lock' => lockFile(['psr/log' => '3.0.0'])]);
    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->refresh()->path)->toBe('app')
        ->and($this->project->sync_status)->toBe(ProjectSyncStatus::Ok);
});

it('does not bring back a deleted project of a monorepo on a push', function () {
    $this->project->update(['path' => 'apps/web', 'content_hash' => 'old']);
    fakeGitHubRepository(['apps/web/composer.lock' => lockFile([]), 'apps/api/composer.lock' => lockFile([])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect(Project::sole()->path)->toBe('apps/web');
});

it('keeps what it knew when the lock file is broken', function () {
    $this->project->update(['content_hash' => 'old']);
    ProjectPackage::factory()->for($this->project)->create();
    fakeGitHubRepository(['composer.lock' => '<<<<<<< HEAD']);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->refresh()->sync_status)->toBe(ProjectSyncStatus::Failed)
        ->and($this->project->sync_error)->toContain('merge conflict')
        ->and($this->project->packages()->count())->toBe(1);
});

it('reads the chosen branch, and one missing branch does not stop the others', function () {
    $this->project->update(['branch' => 'gone']);
    $other = Project::factory()->pending()->for($this->repository)->for($this->organization)->create(['path' => 'app', 'branch' => 'release/2']);
    fakeGitHubRepository(['app/composer.lock' => lockFile(['psr/log' => '3.0.0'])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->refresh()->sync_status)->toBe(ProjectSyncStatus::Failed)
        ->and($this->project->sync_error)->toContain('gone')
        ->and($other->refresh()->sync_status)->toBe(ProjectSyncStatus::Ok)
        ->and($other->synced_branch)->toBe('release/2');
});

it('shows why the repository can not be reached', function () {
    Http::fake(['*' => Http::response(['message' => 'Bad credentials'], 401)]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->refresh()->sync_status)->toBe(ProjectSyncStatus::Failed)
        ->and($this->project->sync_error)->not->toBeEmpty();
});

it('registers a webhook when the repository has none', function () {
    $this->repository->update(['webhook_id' => null, 'webhook_secret' => null]);
    fakeGitHubRepository(['composer.lock' => lockFile([])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository->refresh());

    expect($this->repository->refresh()->webhook_id)->toBe('7');
});

it('flags malware, but not the own package that shares its name', function () {
    MalwareListing::create(['package_name' => 'evil/tool', 'affected_versions' => '1.0.0']);
    MalwareListing::create(['package_name' => 'acme/tool', 'affected_versions' => '1.0.0']);
    Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'acme/tool']);
    fakeGitHubRepository(['composer.lock' => lockFile(['evil/tool' => '1.0.0', 'acme/tool' => '1.0.0'])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect($this->project->packages()->where('is_malware', true)->pluck('name')->all())->toBe(['evil/tool']);
});

it('leaves vulnerabilities alone when the organization turned scanning off', function () {
    $this->organization->update(['security_audits_enabled' => false]);
    SecurityAdvisory::factory()->create(['package_name' => 'psr/log', 'affected_versions' => '<4.0']);
    fakeGitHubRepository(['composer.lock' => lockFile(['psr/log' => '3.0.0'])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect(ProjectPackage::sole()->resolution)->toBeNull();
});

it('reads a repository on any Git server through a clone', function () {
    $work = sys_get_temp_dir().'/pricore-project-'.bin2hex(random_bytes(6));
    mkdir($work.'/app', recursive: true);
    file_put_contents($work.'/app/composer.lock', lockFile(['psr/log' => '3.0.0']));
    $git = fn (string ...$arguments) => Process::path($work)->run(['git', '-c', 'user.name=Pricore', '-c', 'user.email=pricore@example.com', '-c', 'commit.gpgsign=false', '-c', 'init.defaultBranch=trunk', ...$arguments])->throw()->output();
    $git('init', '-q');
    $git('add', '.');
    $git('commit', '-q', '-m', 'init');
    $commit = trim($git('rev-parse', 'HEAD'));
    $git('clone', '-q', '--bare', $work, "{$work}/clone.git");

    $provider = new CachedGitProvider("{$work}/clone.git", 'x');

    expect($provider->findFiles($commit, 'composer.lock'))->toBe(['app/composer.lock'])
        ->and($provider->getLastCommit($commit, 'app/composer.lock')?->sha)->toBe($commit)
        ->and($provider->getLastCommit($commit, 'app/composer.lock')?->committedAt?->isToday())->toBeTrue()
        ->and($provider->getLastCommit($commit, 'missing'))->toBeNull();

    File::deleteDirectory($work);
});

it('does not bring back a deleted project while the remaining one can not be read', function () {
    $this->project->update(['path' => 'apps/a']);
    fakeGitHubRepository(['apps/a/composer.lock' => '<<<<<<< HEAD', 'apps/b/composer.lock' => lockFile([])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect(Project::sole()->path)->toBe('apps/a');
});

it('keeps the name a user gave when the lock file turns up in a directory', function () {
    $this->project->update(['name' => 'Web shop']);
    fakeGitHubRepository(['app/composer.lock' => lockFile([])]);

    SyncRepositoryProjectsJob::dispatchSync($this->repository);

    expect(Project::sole())->path->toBe('app')->name->toBe('Web shop');
});

it('waits when another repository with the same credential reached the rate limit', function () {
    $gitCredential = UserGitCredential::factory()->create();
    $this->repository->update(['git_credential_uuid' => $gitCredential->uuid]);
    $other = Repository::factory()->github()->forOrganization($this->organization)->create(['git_credential_uuid' => $gitCredential->uuid]);
    ReleaseWhenRateLimited::remember($other, 90);

    $syncRepositoryProjectsJob = (new SyncRepositoryProjectsJob($this->repository))->withFakeQueueInteractions();
    $releaseWhenRateLimited = collect($syncRepositoryProjectsJob->middleware())->whereInstanceOf(ReleaseWhenRateLimited::class)->sole();
    $releaseWhenRateLimited->handle($syncRepositoryProjectsJob, fn () => $this->fail('The job ran.'));

    $syncRepositoryProjectsJob->assertReleased();
    expect($this->project->refresh()->sync_status)->toBe(ProjectSyncStatus::Pending);
});
