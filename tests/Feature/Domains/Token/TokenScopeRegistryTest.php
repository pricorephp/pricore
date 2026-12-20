<?php

use App\Domains\Mcp\Servers\PricoreServer;
use App\Domains\Mcp\Tools\CreateAccessTokenTool;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Domains\Token\Services\TokenScopeRegistry;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $tokenScopeRegistry = app(TokenScopeRegistry::class);
    $tokenScopeRegistry->register('read:widgets', 'Read widgets');
    $tokenScopeRegistry->register('write:widgets', 'Manage widgets');

    Route::middleware(['api', 'api.token'])->prefix('api/v1')->group(function () {
        Route::get('widgets', fn () => 'ok')->middleware('scope:read:widgets');
        Route::middleware('organization.member')->group(function () {
            Route::get('organizations/{organization:slug}/widgets', fn (Organization $organization) => 'ok')->middleware('scope:read:widgets');
            Route::post('organizations/{organization:slug}/widgets', fn (Organization $organization) => 'ok')->middleware('scope:write:widgets');
        });
    });

    $this->user = User::factory()->create();
    $this->organization = Organization::factory()->create(['slug' => 'acme', 'owner_uuid' => $this->user->uuid]);
    joinOrganization($this->organization, $this->user, OrganizationRole::Owner);
});

it('keeps registered scopes for the lifetime of the app', function () {
    expect(app(TokenScopeRegistry::class)->registered())->toBe([
        'read:widgets' => 'Read widgets',
        'write:widgets' => 'Manage widgets',
    ]);
});

it('refuses to register a built-in scope', function () {
    app(TokenScopeRegistry::class)->register(TokenScope::ReadPackages->value, 'Packages');
})->throws(InvalidArgumentException::class);

it('offers registered scopes when creating tokens', function () {
    $this->actingAs($this->user)
        ->get(route('settings.tokens.index'))
        ->assertInertia(fn (Assert $page) => $page->where('additionalTokenScopes', [
            'read:widgets' => 'Read widgets',
            'write:widgets' => 'Manage widgets',
        ]));

    $this->actingAs($this->user)
        ->get('/organizations/acme/settings/tokens')
        ->assertInertia(fn (Assert $page) => $page->where('additionalTokenScopes.write:widgets', 'Manage widgets'));
});

it('stores registered scopes on personal and organization tokens', function () {
    $this->actingAs($this->user)
        ->post(route('settings.tokens.store'), ['name' => 'Personal', 'scopes' => ['composer', 'read:widgets']])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->user)
        ->post('/organizations/acme/settings/tokens', ['name' => 'Organization', 'scopes' => ['composer', 'write:widgets']])
        ->assertSessionHasNoErrors();

    expect(AccessToken::query()->where('name', 'Personal')->value('scopes'))->toBe(['composer', 'read:widgets'])
        ->and(AccessToken::query()->where('name', 'Organization')->value('scopes'))->toBe(['composer', 'write:widgets']);
});

it('accepts registered scopes in the REST API and rejects unknown ones', function () {
    $plainToken = personalAccessToken($this->user, [...TokenScope::cases(), 'read:widgets']);

    $this->withToken($plainToken)
        ->postJson('/api/v1/user/tokens', ['name' => 'CI', 'scopes' => ['read:widgets']])
        ->assertCreated()
        ->assertJsonPath('scopes', ['read:widgets']);

    $this->withToken($plainToken)
        ->postJson('/api/v1/user/tokens', ['name' => 'CI', 'scopes' => ['write:widgets']])
        ->assertForbidden();

    $this->withToken($plainToken)
        ->postJson('/api/v1/user/tokens', ['name' => 'CI', 'scopes' => ['write:gadgets']])
        ->assertUnprocessable();
});

it('accepts registered scopes in the MCP token tool and rejects unknown ones', function () {
    PricoreServer::actingAs($this->user)
        ->tool(CreateAccessTokenTool::class, ['organization' => 'acme', 'name' => 'CI', 'scopes' => ['composer', 'read:widgets']])
        ->assertOk()
        ->assertStructuredContent(fn (AssertableJson $json) => $json->where('scopes', ['composer', 'read:widgets'])->etc());

    PricoreServer::actingAs($this->user)
        ->tool(CreateAccessTokenTool::class, ['organization' => 'acme', 'name' => 'CI', 'scopes' => ['write:gadgets']])
        ->assertHasErrors();

    expect(AccessToken::query()->where('name', 'CI')->value('scopes'))->toBe(['composer', 'read:widgets']);
});

it('enforces registered scopes in the scope middleware', function () {
    $this->withToken(personalAccessToken($this->user, ['read:widgets']))->get('/api/v1/widgets')->assertOk();
    $this->withToken(personalAccessToken($this->user, [TokenScope::ReadPackages]))->getJson('/api/v1/widgets')->assertForbidden();
});

it('treats only registered read scopes as read-only for viewers', function () {
    $viewer = User::factory()->create();
    joinOrganization($this->organization, $viewer, OrganizationRole::Viewer);
    $plainToken = personalAccessToken($viewer, ['read:widgets', 'write:widgets']);

    $this->withToken($plainToken)->getJson('/api/v1/organizations/acme/widgets')->assertOk();
    $this->withToken($plainToken)->postJson('/api/v1/organizations/acme/widgets')->assertForbidden();
    $this->withToken(personalAccessToken($this->user, ['write:widgets']))->postJson('/api/v1/organizations/acme/widgets')->assertOk();
});

it('checks registered scopes on the token', function () {
    $accessToken = AccessToken::factory()->forUser($this->user)->withScopes(['composer', 'write:widgets'])->create();

    expect($accessToken->hasScope('write:widgets'))->toBeTrue()
        ->and($accessToken->hasScope('read:widgets'))->toBeFalse()
        ->and($accessToken->hasApiAccess())->toBeTrue()
        ->and(AccessToken::factory()->forUser($this->user)->withScopes(['composer', 'write:gadgets'])->create()->hasApiAccess())->toBeFalse();
});
