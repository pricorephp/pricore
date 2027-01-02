<?php

use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Project\Actions\AssessProjectAction;
use App\Domains\Project\Contracts\Enums\PackageResolution;
use App\Domains\Project\Contracts\Enums\ProjectSyncStatus;
use App\Domains\Project\Jobs\AssessProjectJob;
use App\Domains\Project\Jobs\SyncRepositoryProjectsJob;
use App\Domains\Repository\Jobs\SyncRepositoryJob;
use App\Domains\Security\Actions\FetchAdvisoriesAction;
use App\Domains\Security\Actions\SyncAdvisoriesAction;
use App\Domains\Security\Actions\SyncMalwareListAction;
use App\Domains\Security\Contracts\Data\AdvisorySyncResultData;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Domains\Security\Services\PackagistMalwareListClient;
use App\Models\AdvisorySyncMetadata;
use App\Models\MalwareListing;
use App\Models\Organization;
use App\Models\OrganizationSshKey;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Project;
use App\Models\ProjectPackage;
use App\Models\Repository;
use App\Models\SecurityAdvisory;
use App\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakePackageAccessResolver;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();

    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->owner->uuid]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);
    joinOrganization($this->organization, $this->member);

    $this->project = fn (string $name, array $packages = [], array $attributes = []) => tap(
        Project::factory()->for($this->organization)->create(['name' => $name, ...$attributes]),
        function (Project $project) use ($packages) {
            foreach ($packages as $package => $data) {
                ProjectPackage::factory()->for($project)->create(['name' => $package, ...(is_array($data) ? $data : ['version' => $data])]);
            }
            app(AssessProjectAction::class)->handle($project);
        },
    );
    $this->advisory = fn (string $package, string $affected, AdvisorySeverity $severity = AdvisorySeverity::High) => SecurityAdvisory::factory()
        ->create(['package_name' => $package, 'affected_versions' => $affected, 'severity' => $severity]);
    $this->show = fn (Project $project, ?User $user = null) => actingAs($user ?? $this->member)
        ->get("/organizations/acme/projects/{$project->uuid}")
        ->assertOk();
});

it('counts vulnerable packages per project by their most severe advisory', function () {
    ($this->advisory)('a/one', '<2.0', AdvisorySeverity::Low);
    ($this->advisory)('a/one', '<1.5', AdvisorySeverity::Critical);
    ($this->advisory)('a/two', '<2.0', AdvisorySeverity::Medium);
    ($this->project)('shop', ['a/one' => '1.0.0', 'a/two' => '1.0.0', 'a/three' => '1.0.0']);
    ($this->project)('website', ['a/one' => '2.0.0']);

    actingAs($this->member)->get('/organizations/acme/projects')->assertInertia(fn (Assert $page) => $page
        ->component('organizations/projects')
        ->where('canManageProjects', false)
        ->has('projects', 2)
        ->where('projects.0.name', 'shop')
        ->where('projects.0.problemCounts.total', 2)
        ->where('projects.0.problemCounts.updatable', 2)
        ->where('projects.0.problemCounts.critical', 1)
        ->where('projects.0.problemCounts.medium', 1)
        ->where('projects.0.problemCounts.low', 0)
        ->where('projects.1.problemCounts.total', 0));
});

it('finds projects by name, installed package and version', function (string $search, array $expected) {
    ($this->project)('shop', ['monolog/monolog' => '2.9.1', 'psr/log' => '3.0.0']);
    ($this->project)('website', ['monolog/monolog' => '3.5.0']);
    ($this->project)('intranet', ['psr/log' => '2.0.0']);

    actingAs($this->member)->get('/organizations/acme/projects?'.http_build_query(['search' => $search]))->assertInertia(fn (Assert $page) => $page
        ->where('projects', fn ($projects) => $projects->pluck('name')->all() === $expected)
        ->where('searchError', null));
})->with([
    'project' => ['SHO', ['shop']],
    'package' => ['monolog', ['shop', 'website']],
    'constraint' => ['monolog/monolog <3.0', ['shop']],
    'constraint without a space' => ['monolog/monolog<3.0', ['shop']],
    'as in composer require' => ['monolog/monolog:^3.0', ['website']],
    'exact version' => ['monolog/monolog 2.9.1', ['shop']],
    'wildcard characters' => ['mono_og', []],
]);

it('shows the version a search matched, and says when it can not read the constraint', function () {
    ($this->project)('shop', ['monolog/monolog' => '2.9.1']);

    actingAs($this->member)->get('/organizations/acme/projects?search=monolog')->assertInertia(fn (Assert $page) => $page
        ->where('projects.0.matchedPackages', [['name' => 'monolog/monolog', 'version' => '2.9.1']])
        ->where('projects.0.matchedPackagesCount', 1));
    actingAs($this->member)->get('/organizations/acme/projects?search='.urlencode('monolog/monolog what?'))->assertInertia(fn (Assert $page) => $page
        ->has('projects', 0)
        ->whereNot('searchError', null));
});

it('gives the command for each problem and one for all updates', function () {
    foreach (['a/update', 'b/update', 'c/raise', 'd/blocked'] as $name) {
        ($this->advisory)($name, '<2.0.1');
    }
    ($this->advisory)('e/hopeless', '>=1.0', AdvisorySeverity::Critical);
    ($this->advisory)('f/branch', '<2.0');
    $project = ($this->project)('shop', [
        'a/update' => ['version' => '1.0.0', 'root_constraint' => '>=1.0'],
        'b/update' => ['version' => '1.0.0', 'dependency_path' => ['a/update']],
        'c/raise' => ['version' => '1.0.0', 'root_constraint' => '^1.0', 'is_root_dev' => true],
        'd/blocked' => ['version' => '1.0.0'],
        'e/hopeless' => ['version' => '1.0.0', 'abandoned' => 'x/better'],
        'f/branch' => ['version' => 'dev-main'],
        'x/strict' => ['version' => '1.0.0', 'requirements' => [['name' => 'd/blocked', 'constraint' => '^1.0']]],
    ]);

    ($this->show)($project)->assertInertia(fn (Assert $page) => $page
        ->component('organizations/projects/show')
        ->where('problems.updateAllCommand', 'composer update a/update b/update -W')
        ->has('problems.problems', 5)
        ->where('problems.problems.0.name', 'e/hopeless')
        ->where('problems.problems.0.resolution', PackageResolution::NoFix->value)
        ->where('problems.problems.0.command', null)
        ->where('problems.problems.0.abandoned', 'x/better')
        ->where('problems.problems.1.command', 'composer update a/update -W')
        ->where('problems.problems.1.fixedIn', '2.0.1')
        ->where('problems.problems.2.dependencyPath', ['a/update'])
        ->where('problems.problems.3.command', 'composer require c/raise:^2.0.1 --dev -W')
        ->where('problems.problems.3.projectConstraint', '^1.0')
        ->where('problems.problems.3.isMajorUpdate', true)
        ->where('problems.problems.4.command', 'composer why-not d/blocked 2.0.1')
        ->where('problems.problems.4.blockers.0.name', 'x/strict')
        ->where('problems.uncheckable', [['name' => 'f/branch', 'version' => 'dev-main']]));
});

it('points to the own package that holds a fix back', function () {
    ($this->advisory)('d/blocked', '<2.0');
    $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'Acme/Tools']);
    $project = ($this->project)('shop', [
        'd/blocked' => '1.0.0',
        'acme/tools' => ['version' => '1.0.0', 'requirements' => [['name' => 'd/blocked', 'constraint' => '^1.0']]],
    ]);

    ($this->show)($project)->assertInertia(fn (Assert $page) => $page
        ->where('problems.problems.0.blockers.0.ownPackageUuid', $package->uuid));
});

it('puts malware first and gives no command that could install another version of it', function () {
    ($this->advisory)('a/one', '<2.0', AdvisorySeverity::Critical);
    ($this->advisory)('evil/tool', '<2.0', AdvisorySeverity::Low);
    MalwareListing::create(['package_name' => 'evil/tool', 'affected_versions' => '1.0.0']);
    $project = ($this->project)('shop', ['a/one' => '1.0.0', 'evil/tool' => '1.0.0']);

    ($this->show)($project)->assertInertia(fn (Assert $page) => $page
        ->where('problems.problems.0.name', 'evil/tool')
        ->where('problems.problems.0.command', null)
        ->whereNot('problems.problems.0.malwareUrl', null)
        ->where('problems.updateAllCommand', null));
});

it('never mentions packages the user has no access to', function () {
    FakePackageAccessResolver::hiding('acme/secret');
    Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'acme/secret']);
    $visible = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'acme/visible']);
    ($this->advisory)('acme/secret', '<2.0');
    ($this->advisory)('d/blocked', '<2.0');
    $project = ($this->project)('shop', [
        'acme/secret' => ['version' => '1.0.0', 'requirements' => [['name' => 'd/blocked', 'constraint' => '^1.0']]],
        'acme/visible' => ['version' => '1.0.0', 'dependency_path' => ['acme/secret']],
        'd/blocked' => ['version' => '1.0.0', 'dependency_path' => ['acme/secret']],
    ]);

    $response = ($this->show)($project);
    $response->assertInertia(fn (Assert $page) => $page
        ->where('project.problemCounts.total', 1)
        ->has('problems.problems', 1)
        ->where('problems.problems.0.dependencyPath', [null])
        ->where('problems.problems.0.blockers.0.name', null)
        ->loadDeferredProps(fn (Assert $page) => $page->has('packages', 2)));

    expect($response->getContent())->not->toContain('acme/secret')
        ->and(actingAs($this->member)->get('/organizations/acme/projects?search=secret')->getContent())->not->toContain('acme/secret')
        ->and(actingAs($this->member)->get("/organizations/acme/packages/{$visible->uuid}")->getContent())->not->toContain('acme/secret');
});

it('lists own packages first and tells which are behind', function () {
    $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'acme/tools']);
    PackageVersion::factory()->forPackage($package)->create(['version' => 'v1.2.0', 'normalized_version' => '1.2.0.0']);
    $project = ($this->project)('shop', ['a/first' => '1.0.0', 'acme/tools' => ['version' => '1.1.0', 'root_constraint' => '^1.0']]);

    ($this->show)($project)->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $page) => $page
            ->where('packages.0.name', 'acme/tools')
            ->where('packages.0.isOwn', true)
            ->where('packages.0.isBehind', true)
            ->where('packages.0.latestVersion', 'v1.2.0')
            ->where('packages.0.packageUuid', $package->uuid)
            ->where('packages.1.isOwn', false)));
});

it('shows on a package which projects use it', function () {
    $package = Package::factory()->withoutRepository()->forOrganization($this->organization)->create(['name' => 'Acme/Tools']);
    PackageVersion::factory()->forPackage($package)->create(['version' => '1.2.0', 'normalized_version' => '1.2.0.0']);
    ($this->project)('website', ['acme/tools' => ['version' => '1.2.0', 'dependency_path' => ['acme/kit', 'x/y']]]);
    ($this->project)('shop', ['acme/tools' => ['version' => '1.1.0', 'root_constraint' => '^1.0']]);
    ($this->project)('other', ['a/b' => '1.0.0']);
    Project::factory()->has(ProjectPackage::factory()->state(['name' => 'acme/tools']), 'packages')->create();

    actingAs($this->member)->get("/organizations/acme/packages/{$package->uuid}")->assertInertia(fn (Assert $page) => $page
        ->has('usages', 2)
        ->where('usages.0.projectName', 'shop')
        ->where('usages.0.isBehind', true)
        ->where('usages.0.constraint', '^1.0')
        ->where('usages.1.isBehind', false)
        ->where('usages.1.via', 'acme/kit'));
});

it('warns which projects use the packages of a repository', function () {
    $repository = Repository::factory()->github()->forOrganization($this->organization)->create();
    Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/tools', 'repository_uuid' => $repository->uuid]);
    ($this->project)('shop', ['acme/tools' => '1.1.0']);
    ($this->project)('other', ['a/b' => '1.0.0']);

    actingAs($this->owner)->get("/organizations/acme/repositories/{$repository->uuid}/edit")
        ->assertInertia(fn (Assert $page) => $page->where('projectNames', ['shop']));
});

it('hides vulnerabilities while scanning is turned off', function () {
    ($this->advisory)('a/one', '<2.0');
    MalwareListing::create(['package_name' => 'evil/tool', 'affected_versions' => '*']);
    $project = ($this->project)('shop', ['a/one' => '1.0.0', 'evil/tool' => '1.0.0']);
    $hasProblem = fn (bool $expected) => fn (Assert $page) => $page->loadDeferredProps(fn (Assert $page) => $page
        ->where('packages.0.hasProblem', $expected)
        ->where('packages.1.hasProblem', $expected));

    ($this->show)($project)->assertInertia($hasProblem(true));
    $this->organization->update(['security_audits_enabled' => false]);

    ($this->show)($project)->assertInertia($hasProblem(false));

    ($this->show)($project)->assertInertia(fn (Assert $page) => $page
        ->where('problems', null)
        ->where('project.problemCounts', null));
});

it('imports repositories once, apart from those that provide packages', function () {
    Repository::factory()->github()->forOrganization($this->organization)->create(['repo_identifier' => 'acme/shop']);
    $import = fn () => actingAs($this->owner)->post('/organizations/acme/projects', [
        'provider' => 'github',
        'repositories' => [['repo_identifier' => 'acme/shop'], ['repo_identifier' => 'acme/website']],
    ])->assertRedirect('/organizations/acme/projects');

    $import();
    $import();

    expect($this->organization->projects()->orderBy('name')->pluck('name')->all())->toBe(['shop', 'website'])
        ->and($this->organization->repositories()->count())->toBe(1)
        ->and($this->organization->activityLogs()->where('type', ActivityType::ProjectAdded)->count())->toBe(2);
    Queue::assertPushed(SyncRepositoryProjectsJob::class, 2);
    Queue::assertPushed(fn (SyncRepositoryProjectsJob $job) => $job->discover);
    Queue::assertNotPushed(SyncRepositoryJob::class);

    actingAs($this->owner)->get('/organizations/acme/repositories')->assertInertia(fn (Assert $page) => $page->has('repositories', 1));
});

it('gives a project on any Git server a webhook secret and only its own SSH key', function () {
    $url = 'https://git.example.com/acme/shop.git';
    $post = fn (string $sshKeyUuid) => actingAs($this->owner)->post('/organizations/acme/projects', [
        'provider' => 'git',
        'ssh_key_uuid' => $sshKeyUuid,
        'repositories' => [['repo_identifier' => $url]],
    ]);

    $post(OrganizationSshKey::factory()->create()->uuid)->assertSessionHasErrors('ssh_key_uuid');
    $post(OrganizationSshKey::factory()->for($this->organization)->create()->uuid)->assertSessionHasNoErrors();

    expect(Project::sole()->repository->webhook_secret)->not->toBeEmpty();
});

it('lets only owners and admins manage projects, and nobody outside the organization see them', function () {
    $project = ($this->project)('shop');
    $url = "/organizations/acme/projects/{$project->uuid}";

    actingAs($this->member)->post('/organizations/acme/projects', ['provider' => 'github', 'repositories' => [['repo_identifier' => 'a/b']]])->assertForbidden();
    actingAs($this->member)->get("{$url}/edit")->assertForbidden();
    actingAs($this->member)->patch($url, ['name' => 'x'])->assertForbidden();
    actingAs($this->member)->post("{$url}/sync")->assertForbidden();
    actingAs($this->member)->delete($url)->assertForbidden();

    $outsider = User::factory()->create();
    actingAs($outsider)->get('/organizations/acme/projects')->assertForbidden();
    actingAs($outsider)->get($url)->assertForbidden();

    $foreign = Project::factory()->create();
    actingAs($this->owner)->get("/organizations/acme/projects/{$foreign->uuid}")->assertNotFound();
});

it('reads the lock file again when the branch changes, not when only the name does', function () {
    $project = ($this->project)('shop');
    $url = "/organizations/acme/projects/{$project->uuid}";

    actingAs($this->owner)->patch($url, ['name' => 'Web shop', 'branch' => ''])->assertRedirect($url);
    Queue::assertNothingPushed();

    actingAs($this->owner)->patch($url, ['name' => 'Web shop', 'branch' => 'release/2.x'])->assertSessionHasNoErrors();
    Queue::assertPushed(SyncRepositoryProjectsJob::class, 1);

    expect($project->refresh())->name->toBe('Web shop')->branch->toBe('release/2.x')->sync_status->toBe(ProjectSyncStatus::Pending);

    foreach (['-x', 'a..b', 'a b', 'a/', 'x:y', 'a\\b'] as $branch) {
        actingAs($this->owner)->patch($url, ['name' => 'Web shop', 'branch' => $branch])->assertSessionHasErrors('branch');
    }
});

it('removes the connection along with its last project', function () {
    $project = ($this->project)('shop', ['a/b' => '1.0.0']);
    $sibling = Project::factory()->for($this->organization)->for($project->repository)->create(['path' => 'api']);

    actingAs($this->owner)->delete("/organizations/acme/projects/{$project->uuid}")->assertRedirect('/organizations/acme/projects');
    expect(Repository::whereKey($project->repository_uuid)->exists())->toBeTrue()
        ->and(ProjectPackage::count())->toBe(0);

    actingAs($this->owner)->delete("/organizations/acme/projects/{$sibling->uuid}");
    expect(Repository::whereKey($project->repository_uuid)->exists())->toBeFalse();
});

it('reads the lock files of a repository on every push', function () {
    $project = ($this->project)('shop');
    $project->repository->update(['webhook_id' => '1', 'webhook_secret' => 'secret']);
    $body = '{}';

    $this->call('POST', "/webhooks/github/{$project->repository_uuid}", server: [
        'HTTP_X-GitHub-Event' => 'push',
        'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'secret'),
        'CONTENT_TYPE' => 'application/json',
    ], content: $body)->assertOk();

    Queue::assertPushed(SyncRepositoryProjectsJob::class, 1);
    Queue::assertNotPushed(SyncRepositoryJob::class);
});

it('keeps connections of projects out of the REST API', function () {
    $project = ($this->project)('shop');
    $token = personalAccessToken($this->owner);

    $this->withToken($token)->getJson('/api/v1/organizations/acme/repositories')->assertOk()->assertJsonCount(0, 'data');
    $this->withToken($token)->getJson("/api/v1/organizations/acme/repositories/{$project->repository_uuid}")->assertNotFound();
});

it('checks projects again when an admin starts a scan', function () {
    ($this->project)('shop');

    Bus::fake();
    actingAs($this->owner)->post('/organizations/acme/security/scan');

    Bus::assertBatched(fn ($batch) => $batch->jobs->contains(fn ($job) => $job instanceof AssessProjectJob));
});

it('finds projects with the search on every page', function () {
    $project = ($this->project)('shop');

    actingAs($this->member)->getJson('/organizations/acme/search?query=sho')->assertJsonPath('projects.0.uuid', $project->uuid);
});

it('checks projects again when the advisories changed', function () {
    ($this->project)('shop');
    Project::factory()->for(Organization::factory()->create(['security_audits_enabled' => false]))->create();
    AdvisorySyncMetadata::create(['advisories_count' => 0, 'scan_pending' => true]);
    $this->mock(FetchAdvisoriesAction::class)->shouldReceive('handle')->andReturn(new AdvisorySyncResultData(0, 0));

    app(SyncAdvisoriesAction::class)->handle();

    Queue::assertPushed(AssessProjectJob::class, 1);
});

it('checks only the projects that have a newly listed package again', function () {
    $affected = ($this->project)('shop', ['evil/tool' => '1.0.0']);
    ($this->project)('website', ['good/tool' => '1.0.0']);
    $this->mock(PackagistMalwareListClient::class)->shouldReceive('fetch')->andReturn(['listings' => ['evil/tool' => '1.0.0'], 'lastModified' => null]);

    app(SyncMalwareListAction::class)->handle();

    Queue::assertPushed(AssessProjectJob::class, 1);
    Queue::assertPushed(fn (AssessProjectJob $job) => $job->project->is($affected));
});

it('does not show members a token in the clone URL', function () {
    $repository = Repository::factory()->forProjects()->forOrganization($this->organization)->create([
        'provider' => 'git',
        'repo_identifier' => 'https://deploy:s3cret@git.example.com/acme/shop.git',
    ]);
    $project = ($this->project)('shop', [], ['repository_uuid' => $repository->uuid]);

    expect(($this->show)($project)->getContent())->not->toContain('s3cret')
        ->and(actingAs($this->member)->get('/organizations/acme/projects')->getContent())->not->toContain('s3cret');
});
