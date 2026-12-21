<?php

use App\Domains\Activity\Contracts\Enums\SecurityEventType;
use App\Domains\Activity\Events\SecurityEventOccurred;
use App\Domains\Organization\Contracts\Enums\OrganizationRole;
use App\Domains\Token\Contracts\Enums\TokenScope;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\OrganizationSshKey;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();

    $this->owner = User::factory()->create();
    $this->organization = Organization::factory()->create([
        'name' => 'Acme',
        'slug' => 'acme',
        'owner_uuid' => $this->owner->uuid,
        'anonymous_access_enabled' => false,
    ]);
    joinOrganization($this->organization, $this->owner, OrganizationRole::Owner);

    $this->makeUpload = function (string $version = '1.0.0'): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'pricore-upload-');
        createTestZip($path, ['composer.json' => json_encode(['name' => 'acme/library', 'version' => $version])]);

        return new UploadedFile($path, 'library.zip', 'application/zip', null, true);
    };
});

/**
 * @return array<int, SecurityEventOccurred>
 */
function securityEvents(SecurityEventType $type): array
{
    return Event::dispatched(SecurityEventOccurred::class, fn (SecurityEventOccurred $event) => $event->type === $type)
        ->map(fn (array $arguments) => $arguments[0])
        ->values()
        ->all();
}

it('reports the first use of an access token only', function () {
    $plainToken = personalAccessToken($this->owner);
    AccessToken::query()->update(['last_used_at' => null]);
    Event::fake([SecurityEventOccurred::class]);

    $this->withToken($plainToken)->getJson('/api/v1/user')->assertOk();
    $this->travel(2)->minutes();
    $this->withToken($plainToken)->getJson('/api/v1/user')->assertOk();

    $events = securityEvents(SecurityEventType::AccessTokenFirstUsed);

    expect($events)->toHaveCount(1)
        ->and($events[0]->organization)->toBeNull()
        ->and($events[0]->actor)->toBeInstanceOf(AccessToken::class)
        ->and($events[0]->subject?->is($events[0]->actor))->toBeTrue();
});

it('reports the first use of an organization token with its organization', function () {
    $plainToken = organizationAccessToken($this->organization, [TokenScope::Composer]);
    AccessToken::query()->update(['last_used_at' => null]);
    Event::fake([SecurityEventOccurred::class]);

    $this->withToken($plainToken)->getJson('/acme/packages.json')->assertOk();

    expect(securityEvents(SecurityEventType::AccessTokenFirstUsed)[0]->organization?->is($this->organization))->toBeTrue();
});

it('reports changed token scopes with the scopes before and after', function () {
    $accessToken = AccessToken::factory()->forUser($this->owner)->withScopes([TokenScope::Composer])->create();
    Event::fake([SecurityEventOccurred::class]);

    $this->actingAs($this->owner)
        ->patch(route('settings.tokens.update', $accessToken), ['name' => 'Renamed', 'scopes' => ['composer']]);

    expect(securityEvents(SecurityEventType::AccessTokenScopesChanged))->toBeEmpty();

    $this->actingAs($this->owner)
        ->patch(route('settings.tokens.update', $accessToken), ['name' => 'Renamed', 'scopes' => ['composer', 'read:packages']]);

    $events = securityEvents(SecurityEventType::AccessTokenScopesChanged);

    expect($events)->toHaveCount(1)
        ->and($events[0]->actor?->is($this->owner))->toBeTrue()
        ->and($events[0]->organization)->toBeNull()
        ->and($events[0]->changes)->toBe([
            'before' => ['scopes' => ['composer']],
            'after' => ['scopes' => ['composer', 'read:packages']],
        ]);
});

it('names the request token as the actor of scope changes made through the REST API', function () {
    Event::fake([SecurityEventOccurred::class]);

    $plainToken = organizationAccessToken($this->organization);
    $requestToken = AccessToken::query()->where('token_hash', hash('sha256', $plainToken))->firstOrFail();
    $ciToken = AccessToken::factory()->create([
        'organization_uuid' => $this->organization->uuid,
        'scopes' => [TokenScope::Composer->value],
    ]);

    $this->withToken($plainToken)
        ->patchJson("/api/v1/organizations/acme/tokens/{$ciToken->uuid}", ['name' => 'CI', 'scopes' => ['composer', 'read:packages']])
        ->assertOk();

    $events = securityEvents(SecurityEventType::AccessTokenScopesChanged);

    expect($events)->toHaveCount(1)
        ->and($events[0]->actor)->toBeInstanceOf(AccessToken::class)
        ->and($events[0]->actor->is($requestToken))->toBeTrue()
        ->and($events[0]->subject->is($ciToken))->toBeTrue();
});

it('reports changed organization settings with the values before and after', function () {
    Event::fake([SecurityEventOccurred::class]);

    $this->actingAs($this->owner)->patch('/organizations/acme/settings/general', ['name' => 'Acme Inc', 'slug' => 'acme-inc']);
    $this->actingAs($this->owner)->patch('/organizations/acme-inc/settings/anonymous-access', ['anonymous_access_enabled' => true]);
    $this->actingAs($this->owner)->patch('/organizations/acme-inc/settings/security', [
        'security_audits_enabled' => true,
        'security_notifications_enabled' => false,
    ]);

    $events = securityEvents(SecurityEventType::OrganizationSettingsChanged);

    expect($events)->toHaveCount(3)
        ->and($events[0]->actor?->is($this->owner))->toBeTrue()
        ->and($events[0]->organization?->is($this->organization))->toBeTrue()
        ->and($events[0]->changes)->toBe([
            'before' => ['name' => 'Acme', 'slug' => 'acme'],
            'after' => ['name' => 'Acme Inc', 'slug' => 'acme-inc'],
        ])
        ->and($events[1]->changes)->toBe([
            'before' => ['anonymous_access_enabled' => false],
            'after' => ['anonymous_access_enabled' => true],
        ])
        ->and($events[2]->changes)->toBe([
            'before' => ['security_notifications_enabled' => true],
            'after' => ['security_notifications_enabled' => false],
        ]);
});

it('reports organization settings changed through the REST API with the token as actor', function () {
    $plainToken = personalAccessToken($this->owner, [TokenScope::WriteOrganizations]);
    Event::fake([SecurityEventOccurred::class]);

    $this->withToken($plainToken)->patchJson('/api/v1/organizations/acme', ['name' => 'Acme API'])->assertOk();

    $event = securityEvents(SecurityEventType::OrganizationSettingsChanged)[0];

    expect($event->actor)->toBeInstanceOf(AccessToken::class)
        ->and($event->changes)->toBe(['before' => ['name' => 'Acme'], 'after' => ['name' => 'Acme API']]);
});

it('does not report unrelated organization changes', function () {
    Event::fake([SecurityEventOccurred::class]);

    $this->travel(1)->minute();
    $this->organization->touch();

    expect(securityEvents(SecurityEventType::OrganizationSettingsChanged))->toBeEmpty();
});

it('reports added and removed SSH keys without the private key', function () {
    Event::fake([SecurityEventOccurred::class]);

    $this->actingAs($this->owner)->post('/organizations/acme/settings/ssh-keys', ['name' => 'Deploy key']);
    $organizationSshKey = OrganizationSshKey::query()->where('name', 'Deploy key')->firstOrFail();
    $this->actingAs($this->owner)->delete("/organizations/acme/settings/ssh-keys/{$organizationSshKey->uuid}");

    $added = securityEvents(SecurityEventType::SshKeyAdded)[0];
    $removed = securityEvents(SecurityEventType::SshKeyRemoved)[0];

    expect($added->changes)->toBe(['after' => ['name' => 'Deploy key', 'fingerprint' => $organizationSshKey->fingerprint]])
        ->and($added->subject?->toArray())->not->toHaveKey('private_key')
        ->and($removed->changes)->toBe(['before' => ['name' => 'Deploy key', 'fingerprint' => $organizationSshKey->fingerprint]])
        ->and($removed->actor?->is($this->owner))->toBeTrue();
});

it('reports uploaded package versions', function () {
    $package = Package::factory()->forOrganization($this->organization)->artifact()->create(['name' => 'acme/library']);
    $plainToken = organizationAccessToken($this->organization, [TokenScope::Composer, TokenScope::WritePackages]);
    Event::fake([SecurityEventOccurred::class]);

    $this->actingAs($this->owner)
        ->post("/organizations/acme/packages/{$package->uuid}/versions", ['archive' => ($this->makeUpload)('1.0.0')]);
    $this->withToken($plainToken)
        ->post('/acme/api/packages/upload', ['archive' => ($this->makeUpload)('1.1.0')])
        ->assertCreated();

    $events = securityEvents(SecurityEventType::PackageVersionUploaded);

    expect($events)->toHaveCount(2)
        ->and($events[0]->actor?->is($this->owner))->toBeTrue()
        ->and($events[0]->subject)->toBeInstanceOf(PackageVersion::class)
        ->and($events[0]->changes['after'])->toMatchArray(['package' => 'acme/library', 'version' => '1.0.0', 'replaced' => false])
        ->and($events[1]->actor)->toBeInstanceOf(AccessToken::class)
        ->and($events[1]->organization?->is($this->organization))->toBeTrue();
});

it('reports deleted packages and versions', function () {
    $package = Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/library']);
    $versions = PackageVersion::factory()->forPackage($package)->count(2)->sequence(['version' => '1.0.0'], ['version' => '2.0.0'])->create();
    Event::fake([SecurityEventOccurred::class]);

    $this->withToken(personalAccessToken($this->owner, [TokenScope::DeletePackages]))
        ->deleteJson("/api/v1/organizations/acme/packages/{$package->uuid}/versions/{$versions[0]->uuid}")
        ->assertNoContent();
    $this->actingAs($this->owner)
        ->delete("/organizations/acme/packages/{$package->uuid}/versions/{$versions[1]->uuid}");
    $this->actingAs($this->owner)
        ->delete("/organizations/acme/packages/{$package->uuid}");

    $versionEvents = securityEvents(SecurityEventType::PackageVersionDeleted);
    $packageEvents = securityEvents(SecurityEventType::PackageDeleted);

    expect($versionEvents)->toHaveCount(2)
        ->and($versionEvents[0]->actor)->toBeInstanceOf(AccessToken::class)
        ->and($versionEvents[0]->changes)->toBe(['before' => ['package' => 'acme/library', 'version' => '1.0.0']])
        ->and($versionEvents[1]->actor?->is($this->owner))->toBeTrue()
        ->and($packageEvents)->toHaveCount(1)
        ->and($packageEvents[0]->changes)->toBe(['before' => ['name' => 'acme/library']])
        ->and(Package::query()->whereKey($package->uuid)->exists())->toBeFalse();
});

it('reports packages deleted through the REST API', function () {
    $package = Package::factory()->forOrganization($this->organization)->create(['name' => 'acme/'.Str::random(6)]);
    Event::fake([SecurityEventOccurred::class]);

    $this->withToken(personalAccessToken($this->owner, [TokenScope::DeletePackages]))
        ->deleteJson("/api/v1/organizations/acme/packages/{$package->uuid}")
        ->assertNoContent();

    expect(securityEvents(SecurityEventType::PackageDeleted)[0]->organization?->is($this->organization))->toBeTrue();
});
