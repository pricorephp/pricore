<?php

use App\Domains\Package\Contracts\Interfaces\PackageAccessResolverInterface;
use App\Domains\Package\Services\OrganizationPackageAccessResolver;
use App\Models\AccessToken;
use App\Models\Organization;
use App\Models\Package;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Tests\Fakes\FakePackageAccessResolver;

it('lets every actor see all packages of the organization by default', function () {
    $organization = Organization::factory()->create();
    $packages = Package::factory()->count(2)->forOrganization($organization)->create();
    Package::factory()->create();

    $packageAccessResolver = app(PackageAccessResolverInterface::class);

    expect($packageAccessResolver)->toBeInstanceOf(OrganizationPackageAccessResolver::class);

    foreach ([User::factory()->create(), AccessToken::factory()->forOrganization($organization)->create(), null] as $actor) {
        expect($packageAccessResolver->visiblePackagesQuery($actor, $organization)->pluck('uuid')->sort()->values()->all())
            ->toBe($packages->pluck('uuid')->sort()->values()->all())
            ->and($packageAccessResolver->canAccess($actor, $packages->first()))->toBeTrue();
    }
});

it('keeps a binding registered before the app', function () {
    app()->forgetInstance(PackageAccessResolverInterface::class);
    app()->bind(PackageAccessResolverInterface::class, fn () => new FakePackageAccessResolver([]));

    (new AppServiceProvider(app()))->register();

    expect(app(PackageAccessResolverInterface::class))->toBeInstanceOf(FakePackageAccessResolver::class);
});
