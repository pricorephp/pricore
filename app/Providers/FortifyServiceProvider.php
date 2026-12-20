<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Domains\Auth\Contracts\Interfaces\LoginRedirectorInterface;
use App\Http\Data\RegistrationCopyData;
use App\Http\Responses\PasskeyDeletedResponse;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Contracts\PasskeyDeletedResponse as PasskeyDeletedResponseContract;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(PasskeyDeletedResponseContract::class, PasskeyDeletedResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        Fortify::confirmPasswordsUsing(function (User $user, ?string $password) {
            if (! $user->has_password) {
                return true;
            }

            return Hash::check($password ?? '', $user->password ?? '');
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(function (Request $request) {
            $emailFirst = app(LoginRedirectorInterface::class)->asksForEmailFirst();

            return Inertia::render('auth/login', [
                'emailFirst' => $emailFirst,
                // The address confirmed in the email step, kept after a failed password attempt
                'email' => $emailFirst ? ($request->session()->get('login_email') ?? $request->old('email')) : null,
                'canResetPassword' => Features::enabled(Features::resetPasswords()),
                'canRegister' => Features::enabled(Features::registration())
                    && (config('fortify.sign_up_enabled') || session('invitation_token')),
                'githubEnabled' => ! empty(config('services.github.client_id')),
                'gitlabEnabled' => ! empty(config('services.gitlab.client_id')),
                'passkeysEnabled' => Features::enabled(Features::passkeys()),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(function () {
            if (! config('fortify.sign_up_enabled') && ! session('invitation_token')) {
                return redirect()->route('login');
            }

            return Inertia::render('auth/register', [
                'githubEnabled' => ! empty(config('services.github.client_id')),
                'gitlabEnabled' => ! empty(config('services.gitlab.client_id')),
                'copy' => RegistrationCopyData::fromConfig(),
            ]);
        });

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn (Request $request) => Inertia::render('auth/confirm-password', [
            'hasPassword' => $request->user()?->has_password,
            'hasPasskeys' => Features::enabled(Features::passkeys()) && $request->user()?->hasPasskeysEnabled(),
        ]));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('login-email', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->string(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }
}
