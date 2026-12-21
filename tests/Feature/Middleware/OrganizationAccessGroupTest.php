<?php

use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);

    $this->seen = [];

    app()->instance('organization-access-probe', function (Request $request, Closure $next) {
        $this->seen[] = [
            'user' => $request->user()?->uuid,
            'organization' => $request->route('organization'),
        ];

        return $next($request);
    });

    app(Kernel::class)->appendMiddlewareToGroup('organization.access', OrganizationAccessProbe::class);
});

class OrganizationAccessProbe
{
    public function handle(Request $request, Closure $next): mixed
    {
        return app('organization-access-probe')($request, $next);
    }
}

it('runs middleware added to the group on organization pages, after membership is checked', function (string $path) {
    $this->actingAs($this->user)->get(str_replace('{slug}', $this->organization->slug, $path))->assertOk();

    expect($this->seen)->toHaveCount(1)
        ->and($this->seen[0]['user'])->toBe($this->user->uuid)
        ->and($this->seen[0]['organization'])->toBeInstanceOf(Organization::class);
})->with([
    'overview' => '/organizations/{slug}',
    'packages' => '/organizations/{slug}/packages',
    'settings' => '/organizations/{slug}/settings/general',
    'members' => '/organizations/{slug}/settings/members',
]);

it('does not run the group for non-members', function () {
    $outsider = User::factory()->create();

    $this->actingAs($outsider)->get("/organizations/{$this->organization->slug}")->assertForbidden();

    expect($this->seen)->toBeEmpty();
});

it('does not run the group outside organization pages, the REST API or the Composer registry', function () {
    $this->actingAs($this->user)->get('/settings/profile')->assertOk();
    $this->withToken(personalAccessToken($this->user))->getJson("/api/v1/organizations/{$this->organization->slug}")->assertOk();
    $this->withToken(personalAccessToken($this->user))->getJson("/{$this->organization->slug}/packages.json")->assertOk();

    expect($this->seen)->toBeEmpty();
});

it('lets the group reject requests', function () {
    app()->instance('organization-access-probe', fn () => abort(403));

    $this->actingAs($this->user)->get("/organizations/{$this->organization->slug}")->assertForbidden();
});

it('has the group on every web route within an organization', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'organizations/{organization}'));

    $routesWithoutGroup = $routes
        ->reject(fn ($route) => in_array('organization.access', $route->middleware(), true))
        ->map(fn ($route) => $route->uri())
        ->values()
        ->all();

    expect($routes)->not->toBeEmpty()
        ->and($routesWithoutGroup)->toBe([]);
});
