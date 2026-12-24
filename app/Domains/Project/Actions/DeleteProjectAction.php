<?php

namespace App\Domains\Project\Actions;

use App\Domains\Activity\Actions\RecordActivityTask;
use App\Domains\Activity\Contracts\Enums\ActivityType;
use App\Domains\Repository\Actions\DeleteWebhookAction;
use App\Models\Project;
use App\Models\User;

class DeleteProjectAction
{
    public function __construct(
        protected DeleteWebhookAction $deleteWebhookAction,
        protected RecordActivityTask $recordActivityTask,
    ) {}

    /**
     * The connection to the repository goes along with its last project.
     */
    public function handle(Project $project, User $user): void
    {
        $repository = $project->repository;

        $this->recordActivityTask->handle(
            organization: $project->organization,
            type: ActivityType::ProjectRemoved,
            subject: $project,
            actor: $user,
            properties: ['name' => $project->name],
        );

        $project->delete();

        if ($repository->projects()->doesntExist()) {
            $this->deleteWebhookAction->handle($repository);
            $repository->delete();
        }
    }
}
