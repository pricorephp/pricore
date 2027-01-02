<?php

use App\Domains\Auth\Http\Controllers\LoginEmailController;
use App\Domains\Mirror\Http\Controllers\MirrorController;
use App\Domains\Mirror\Http\Controllers\SyncMirrorController;
use App\Domains\Organization\Http\Controllers\DismissOnboardingController;
use App\Domains\Organization\Http\Controllers\InvitationController;
use App\Domains\Organization\Http\Controllers\MemberController;
use App\Domains\Organization\Http\Controllers\OrganizationController;
use App\Domains\Organization\Http\Controllers\SettingsController;
use App\Domains\Organization\Http\Controllers\SshKeyController;
use App\Domains\Package\Http\Controllers\ArtifactController;
use App\Domains\Package\Http\Controllers\PackageController;
use App\Domains\Package\Http\Controllers\PackageVersionController;
use App\Domains\Project\Http\Controllers\ProjectController;
use App\Domains\Project\Http\Controllers\SyncProjectController;
use App\Domains\Release\Http\Controllers\ReleaseController;
use App\Domains\Repository\Http\Controllers\Api\RepositorySuggestionController;
use App\Domains\Repository\Http\Controllers\RepositoryController;
use App\Domains\Repository\Http\Controllers\SyncRepositoryController;
use App\Domains\Repository\Http\Controllers\SyncWebhookController;
use App\Domains\Repository\Http\Controllers\TagFormatPreviewController;
use App\Domains\Search\Http\Controllers\SearchController;
use App\Domains\Security\Http\Controllers\ScanSecurityController;
use App\Domains\Security\Http\Controllers\SecurityDismissalController;
use App\Domains\Security\Http\Controllers\SecurityOverviewController;
use App\Domains\Security\Http\Controllers\SecuritySettingsController;
use App\Domains\Token\Http\Controllers\TokenController;
use App\Domains\Token\Http\Controllers\UpdateAnonymousAccessController;
use App\Http\Controllers\AcceptInvitationController;
use App\Http\Controllers\Auth\GitHubAuthController;
use App\Http\Controllers\Auth\GitLabAuthController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('auth/github/redirect', [GitHubAuthController::class, 'redirect'])->name('auth.github.redirect');
    Route::get('auth/gitlab/redirect', [GitLabAuthController::class, 'redirect'])->name('auth.gitlab.redirect');
    Route::post('login/email', LoginEmailController::class)->middleware('throttle:login-email')->name('login.email');
});

Route::get('auth/github/callback', [GitHubAuthController::class, 'callback'])->name('auth.github.callback');
Route::get('auth/gitlab/callback', [GitLabAuthController::class, 'callback'])->name('auth.gitlab.callback');

// Invitation acceptance (show page is public, accept requires auth)
Route::get('invitations/{token}/accept', [AcceptInvitationController::class, 'show'])->name('invitations.show');
Route::post('invitations/{token}/accept', [AcceptInvitationController::class, 'accept'])
    ->middleware(['auth', 'verified'])
    ->name('invitations.accept');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('releases', ReleaseController::class)->name('releases.index');

    // Organizations
    Route::get('organizations', [OrganizationController::class, 'index'])->name('organizations.index');
    Route::post('organizations', [OrganizationController::class, 'store'])->name('organizations.store');

    // Organization routes (membership-gated, with access tracking)
    Route::middleware(['organization.member', 'track.organization', 'organization.access'])->group(function () {
        Route::get('organizations/{organization:slug}', [OrganizationController::class, 'show'])->name('organizations.show');
        Route::delete('organizations/{organization:slug}', [OrganizationController::class, 'destroy'])->name('organizations.destroy');
        Route::post('organizations/{organization:slug}/dismiss-onboarding', DismissOnboardingController::class)->name('organizations.dismiss-onboarding');
        Route::get('organizations/{organization:slug}/search', SearchController::class)->name('organizations.search');
        Route::get('organizations/{organization:slug}/packages', [PackageController::class, 'index'])->name('organizations.packages.index');
        Route::post('organizations/{organization:slug}/packages/upload', [ArtifactController::class, 'store'])->name('organizations.packages.upload');
        Route::get('organizations/{organization:slug}/packages/{package:uuid}', [PackageController::class, 'show'])->name('organizations.packages.show');
        Route::delete('organizations/{organization:slug}/packages/{package:uuid}', [PackageController::class, 'destroy'])->name('organizations.packages.destroy');
        Route::post('organizations/{organization:slug}/packages/{package:uuid}/versions', [ArtifactController::class, 'storeVersion'])->name('organizations.packages.versions.store');
        Route::delete('organizations/{organization:slug}/packages/{package:uuid}/versions/{version:uuid}', [PackageVersionController::class, 'destroy'])->name('organizations.packages.versions.destroy');
        Route::get('organizations/{organization:slug}/security', [SecurityOverviewController::class, 'index'])->name('organizations.security.index');
        Route::post('organizations/{organization:slug}/security/scan', ScanSecurityController::class)->name('organizations.security.scan');
        Route::post('organizations/{organization:slug}/security/dismissals', [SecurityDismissalController::class, 'store'])->name('organizations.security.dismissals.store');
        Route::delete('organizations/{organization:slug}/security/dismissals', [SecurityDismissalController::class, 'destroy'])->name('organizations.security.dismissals.destroy');
        Route::get('organizations/{organization:slug}/projects', [ProjectController::class, 'index'])->name('organizations.projects.index');
        Route::post('organizations/{organization:slug}/projects', [ProjectController::class, 'store'])->name('organizations.projects.store');
        Route::get('organizations/{organization:slug}/projects/{project:uuid}', [ProjectController::class, 'show'])->name('organizations.projects.show');
        Route::get('organizations/{organization:slug}/projects/{project:uuid}/edit', [ProjectController::class, 'edit'])->name('organizations.projects.edit');
        Route::patch('organizations/{organization:slug}/projects/{project:uuid}', [ProjectController::class, 'update'])->name('organizations.projects.update');
        Route::delete('organizations/{organization:slug}/projects/{project:uuid}', [ProjectController::class, 'destroy'])->name('organizations.projects.destroy');
        Route::post('organizations/{organization:slug}/projects/{project:uuid}/sync', SyncProjectController::class)->name('organizations.projects.sync');

        Route::get('organizations/{organization:slug}/repositories', [RepositoryController::class, 'index'])->name('organizations.repositories.index');
        Route::post('organizations/{organization:slug}/repositories', [RepositoryController::class, 'store'])->name('organizations.repositories.store');
        Route::post('organizations/{organization:slug}/repositories/bulk', [RepositoryController::class, 'bulkStore'])->name('organizations.repositories.bulk-store');
        Route::get('organizations/{organization:slug}/repositories/suggest', [RepositorySuggestionController::class, 'index'])->name('organizations.repositories.suggest');
        Route::get('organizations/{organization:slug}/repositories/owners', [RepositorySuggestionController::class, 'owners'])->name('organizations.repositories.owners');
        Route::get('organizations/{organization:slug}/repositories/{repository:uuid}', [RepositoryController::class, 'show'])->name('organizations.repositories.show');
        Route::get('organizations/{organization:slug}/repositories/{repository:uuid}/edit', [RepositoryController::class, 'edit'])->name('organizations.repositories.edit');
        Route::get('organizations/{organization:slug}/repositories/{repository:uuid}/tag-format-preview', TagFormatPreviewController::class)->name('organizations.repositories.tag-format-preview');
        Route::patch('organizations/{organization:slug}/repositories/{repository:uuid}', [RepositoryController::class, 'update'])->name('organizations.repositories.update');
        Route::delete('organizations/{organization:slug}/repositories/{repository:uuid}', [RepositoryController::class, 'destroy'])->name('organizations.repositories.destroy');
        Route::post('organizations/{organization:slug}/repositories/{repository:uuid}/sync', SyncRepositoryController::class)->name('organizations.repositories.sync');
        Route::post('organizations/{organization:slug}/repositories/{repository:uuid}/webhook/sync', SyncWebhookController::class)->name('organizations.repositories.webhook.sync');

        // Organization settings
        Route::prefix('organizations/{organization:slug}/settings')->name('organizations.settings.')->group(function () {
            Route::get('/', [SettingsController::class, 'index'])->name('index');
            Route::get('general', [SettingsController::class, 'general'])->name('general');
            Route::patch('general', [SettingsController::class, 'update'])->name('update');

            Route::get('members', [MemberController::class, 'index'])->name('members');
            Route::post('members', [MemberController::class, 'store'])->name('members.store');
            Route::patch('members/{member}', [MemberController::class, 'update'])->name('members.update');
            Route::delete('members/{member}', [MemberController::class, 'destroy'])->name('members.destroy');

            Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
            Route::post('invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('invitations.resend');

            Route::get('tokens', [TokenController::class, 'index'])->name('tokens.index');
            Route::post('tokens', [TokenController::class, 'store'])->name('tokens.store');
            Route::patch('tokens/{token}', [TokenController::class, 'update'])->name('tokens.update');
            Route::delete('tokens/{token}', [TokenController::class, 'destroy'])->name('tokens.destroy');
            Route::patch('anonymous-access', UpdateAnonymousAccessController::class)->name('anonymous-access.update');

            Route::get('ssh-keys', [SshKeyController::class, 'index'])->name('ssh-keys');
            Route::post('ssh-keys', [SshKeyController::class, 'store'])->name('ssh-keys.store');
            Route::delete('ssh-keys/{sshKey:uuid}', [SshKeyController::class, 'destroy'])->name('ssh-keys.destroy');

            Route::get('mirrors', [MirrorController::class, 'index'])->name('mirrors.index');
            Route::post('mirrors', [MirrorController::class, 'store'])->name('mirrors.store');
            Route::get('mirrors/{mirror:uuid}', [MirrorController::class, 'show'])->name('mirrors.show');
            Route::delete('mirrors/{mirror:uuid}', [MirrorController::class, 'destroy'])->name('mirrors.destroy');
            Route::post('mirrors/{mirror:uuid}/sync', SyncMirrorController::class)->name('mirrors.sync');

            Route::get('security', [SecuritySettingsController::class, 'index'])->name('security.index');
            Route::patch('security', [SecuritySettingsController::class, 'update'])->name('security.update');

        });
    });
});

require __DIR__.'/settings.php';
