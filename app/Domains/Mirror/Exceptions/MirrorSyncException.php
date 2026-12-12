<?php

namespace App\Domains\Mirror\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * An upstream registry that cannot be mirrored is shown to the user in the
 * sync log and logged by the job, so it is not reported as an application error.
 */
class MirrorSyncException extends Exception implements ShouldntReport
{
    //
}
