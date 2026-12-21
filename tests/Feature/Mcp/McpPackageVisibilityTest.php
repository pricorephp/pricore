<?php

use App\Domains\Mcp\Servers\PricoreServer;
use App\Domains\Mcp\Tools\GetPackageTool;
use App\Domains\Mcp\Tools\ListOrganizationsTool;
use App\Domains\Mcp\Tools\ListRepositoriesTool;
use App\Domains\Mcp\Tools\ListVulnerabilitiesTool;
use App\Domains\Mcp\Tools\SearchPackagesTool;
use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\Repository;
use App\Models\SecurityAdvisory;
use App\Models\SecurityAdvisoryMatch;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\Fakes\FakePackageAccessResolver;

uses()->group('mcp');

beforeEach(function () {
    $this->organization = Organization::factory()->create(['slug' => 'acme']);
    $this->user = User::factory()->create();
    joinOrganization($this->organization, $this->user);

    $repository = Repository::factory()->github()->forOrganization($this->organization)->create(['name' => 'billing']);

    foreach (['acme/visible', 'acme/hidden'] as $name) {
        $package = Package::factory()->forOrganization($this->organization)->forRepository($repository)->create(['name' => $name]);
        $version = PackageVersion::factory()->forPackage($package)->create(['version' => '1.0.0', 'normalized_version' => '1.0.0.0']);

        SecurityAdvisoryMatch::factory()
            ->for(SecurityAdvisory::factory()->severity(AdvisorySeverity::High)->create(['title' => "Issue in {$name}"]), 'advisory')
            ->create(['package_version_uuid' => $version->uuid]);
    }

    $this->fakePackageAccessResolver = FakePackageAccessResolver::hiding('acme/hidden');
});

it('leaves hidden packages out of searches, asking about the signed-in user', function () {
    PricoreServer::actingAs($this->user)
        ->tool(SearchPackagesTool::class, ['organization' => 'acme'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('packages', 1)
            ->where('packages.0.name', 'acme/visible')
            ->etc());

    expect($this->fakePackageAccessResolver->actors)->each(fn ($actor) => $actor->toBeInstanceOf(User::class));
});

it('reports a hidden package like an unknown one', function () {
    PricoreServer::actingAs($this->user)
        ->tool(GetPackageTool::class, ['organization' => 'acme', 'package' => 'acme/hidden'])
        ->assertHasErrors(['Package [acme/hidden] does not exist']);
});

it('leaves vulnerabilities of hidden packages out', function () {
    PricoreServer::actingAs($this->user)
        ->tool(ListVulnerabilitiesTool::class, ['organization' => 'acme'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('vulnerabilities', 1)
            ->where('vulnerabilities.0.package', 'acme/visible')
            ->etc());
});

it('lists only visible packages of repositories', function () {
    PricoreServer::actingAs($this->user)
        ->tool(ListRepositoriesTool::class, ['organization' => 'acme'])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('repositories.0.packages', ['acme/visible'])
            ->etc());
});

it('counts only visible packages of organizations', function () {
    PricoreServer::actingAs($this->user)
        ->tool(ListOrganizationsTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('organizations.0.packages_count', 1)
            ->etc());
});

it('counts visible packages of several organizations in one query', function () {
    foreach (['beta', 'gamma'] as $slug) {
        $organization = Organization::factory()->create(['slug' => $slug, 'name' => ucfirst($slug)]);
        joinOrganization($organization, $this->user);
        Package::factory()->count(2)->forOrganization($organization)->create();
        Package::factory()->forOrganization($organization)->create(['name' => "{$slug}/hidden"]);
        $this->fakePackageAccessResolver->hiddenPackageNames[] = "{$slug}/hidden";
    }

    DB::enableQueryLog();

    PricoreServer::actingAs($this->user)
        ->tool(ListOrganizationsTool::class)
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json
            ->where('organizations', fn ($organizations) => collect($organizations)->pluck('packages_count', 'slug')->sortKeys()->all() == ['acme' => 1, 'beta' => 2, 'gamma' => 2])
            ->etc());

    $packageQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains(unquotedSql($query['query']), 'from packages'));

    expect($packageQueries)->toHaveCount(1);
});
