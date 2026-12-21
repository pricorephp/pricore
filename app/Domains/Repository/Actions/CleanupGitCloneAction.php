<?php

namespace App\Domains\Repository\Actions;

use App\Domains\Repository\Services\GitCloneCache;
use Illuminate\Support\Facades\File;

class CleanupGitCloneAction
{
    public function __construct(private GitCloneCache $gitCloneCache) {}

    public function handle(?string $clonePath): void
    {
        if ($clonePath && File::isDirectory($clonePath) && ! rescue(fn () => $this->gitCloneCache->store($clonePath), false)) {
            File::deleteDirectory($clonePath);
        }
    }
}
