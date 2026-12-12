<?php

namespace App\Domains\Repository\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * A provider refusing or failing a request is shown to the user in the sync
 * log and logged by the job, so it is not reported as an application error.
 */
class GitProviderException extends Exception implements ShouldntReport
{
    //
}
