<?php

namespace App\Domains\Project\Contracts\Enums;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
enum ProjectSyncStatus: string
{
    case Pending = 'pending';
    case Ok = 'ok';
    case MissingLockFile = 'missing_lock_file';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Reading lock file',
            self::Ok => 'Up to date',
            self::MissingLockFile => 'No lock file',
            self::Failed => 'Failed',
        };
    }
}
