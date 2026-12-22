<?php

namespace App\Domains\Project\Jobs;

use App\Domains\Project\Actions\AssessProjectAction;
use App\Domains\Project\Events\ProjectUpdated;
use App\Models\Project;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class AssessProjectJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $timeout = 120;

    public int $tries = 3;

    public int $backoff = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public Project $project,
    ) {}

    public function handle(AssessProjectAction $assessProjectAction): void
    {
        $assessProjectAction->handle($this->project);

        event(new ProjectUpdated($this->project->organization_uuid, $this->project->uuid));
    }
}
