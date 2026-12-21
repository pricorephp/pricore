<?php

namespace App\Domains\Security\Notifications;

use App\Domains\Security\Contracts\Enums\AdvisorySeverity;
use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class NewVulnerabilitiesNotification extends Notification implements ShouldQueue
{
    use Queueable;

    private const int MAX_LISTED = 15;

    /**
     * @param  array<int, array{package: string, summary: string, severity: string, advisories: int}>  $remedies  The most severe first
     */
    public function __construct(
        public Organization $organization,
        public array $remedies,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $total = array_sum(array_column($this->remedies, 'advisories'));
        $packages = count(array_unique(array_column($this->remedies, 'package')));
        $needsAction = $total.' new '.Str::plural('vulnerability', $total).' '.($total === 1 ? 'needs' : 'need').' action';

        $message = (new MailMessage)
            ->subject("{$needsAction} in {$this->organization->name}")
            ->greeting("Security alert for {$this->organization->name}")
            ->line("{$needsAction} in ".$packages.' '.Str::plural('package', $packages).'. What resolves them:');

        foreach (array_slice($this->remedies, 0, self::MAX_LISTED) as $remedy) {
            $severity = AdvisorySeverity::from($remedy['severity'])->label();
            $message->line("- **{$remedy['package']}**: {$remedy['summary']} ({$remedy['advisories']} ".Str::plural('advisory', $remedy['advisories']).", highest severity: {$severity})");
        }

        if (count($this->remedies) > self::MAX_LISTED) {
            $message->line('- and '.(count($this->remedies) - self::MAX_LISTED).' more');
        }

        return $message
            ->line('Vulnerabilities that a regular composer update avoids are not included.')
            ->action('View Security Overview', url("/organizations/{$this->organization->slug}/security"));
    }
}
