<?php

namespace App\Console\Commands;

use App\Domains\Organization\Actions\CreateOrganizationAction;
use App\Domains\Security\Actions\FetchAdvisoriesAction;
use App\Domains\Telemetry\Actions\IsTelemetryEnabledAction;
use App\Models\User;
use Illuminate\Console\Command;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

class InstallCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'pricore:install';

    /**
     * @var string
     */
    protected $description = 'Set up the first user and organization for Pricore';

    public function handle(
        CreateOrganizationAction $createOrganizationAction,
        FetchAdvisoriesAction $fetchAdvisoriesAction,
        IsTelemetryEnabledAction $isTelemetryEnabledAction,
    ): int {
        $this->renderLogo();
        $this->components->info('Let\'s set up your first user and organization.');

        if (User::query()->exists()) {
            if (! confirm('Users already exist. Do you want to continue?', default: false)) {
                $this->components->info('Installation cancelled.');

                return self::SUCCESS;
            }
        }

        $name = text(
            label: 'Your Name',
            required: true,
        );

        $email = text(
            label: 'Email',
            required: true,
            validate: function (string $value) {
                if (! filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return 'Please enter a valid email address.';
                }

                if (User::query()->where('email', $value)->exists()) {
                    return 'A user with this email already exists.';
                }

                return null;
            },
        );

        $password = password(
            label: 'Password',
            required: true,
            validate: fn (string $value) => strlen($value) < 8
                ? 'Password must be at least 8 characters.'
                : null,
        );

        password(
            label: 'Confirm Password',
            required: true,
            validate: fn (string $value) => $value !== $password
                ? 'Passwords do not match.'
                : null,
        );

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'email_verified_at' => now(),
        ]);

        $organizationName = text(
            label: 'Organization name',
            required: true,
        );

        $organization = $createOrganizationAction->handle(
            name: $organizationName,
            ownerUuid: $user->uuid
        );

        $appUrl = config('app.url');

        $this->newLine();
        $this->components->twoColumnDetail('<fg=bright-green;options=bold>User</>', "$user->name <fg=gray>($user->email)</>");
        $this->components->twoColumnDetail('<fg=bright-green;options=bold>Organization</>', "$organization->name <fg=gray>($organization->slug)</>");
        $this->components->twoColumnDetail('<fg=bright-green;options=bold>URL</>', "<href=$appUrl>$appUrl</>");
        $this->newLine();

        $this->components->info('Pricore has been set up successfully! You can now sign in at the URL above.');

        if ($isTelemetryEnabledAction->handle()) {
            $this->line('  Pricore sends an anonymous report once a day: its version, PHP version, database and enabled');
            $this->line('  features, and rough counts of users, packages and downloads. No names, URLs or e-mail addresses.');
            $this->line('  See <href=https://docs.pricore.dev/self-hosting/telemetry>https://docs.pricore.dev/self-hosting/telemetry</>, and set <options=bold>PRICORE_TELEMETRY=false</> to turn it off.');
            $this->newLine();
        }

        if (confirm('Would you like to sync security advisories?', default: true)) {
            $advisorySyncResultData = spin(
                callback: fn () => $fetchAdvisoriesAction->handle(),
                message: 'Syncing security advisories...',
            );

            $this->components->info("Synced {$advisorySyncResultData->total()} security advisories.");
        }

        return self::SUCCESS;
    }

    protected function renderLogo(): void
    {
        $lines = [
            '  ██████╗ ██████╗ ██╗ ██████╗ ██████╗ ██████╗ ███████╗',
            '  ██╔══██╗██╔══██╗██║██╔════╝██╔═══██╗██╔══██╗██╔════╝',
            '  ██████╔╝██████╔╝██║██║     ██║   ██║██████╔╝█████╗  ',
            '  ██╔═══╝ ██╔══██╗██║██║     ██║   ██║██╔══██╗██╔══╝  ',
            '  ██║     ██║  ██║██║╚██████╗╚██████╔╝██║  ██║███████╗',
            '  ╚═╝     ╚═╝  ╚═╝╚═╝ ╚═════╝ ╚═════╝ ╚═╝  ╚═╝╚══════╝',
        ];

        // Red-to-orange gradient
        $colors = ['bright-red', 'bright-red', 'red', 'red', 'yellow', 'yellow'];

        $this->newLine();
        foreach ($lines as $index => $line) {
            $this->line(sprintf('<fg=%s>%s</>', $colors[$index], $line));
        }
        $this->newLine();
    }
}
