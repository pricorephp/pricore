<?php

namespace App\Domains\Telemetry\Http\Middleware;

use App\Domains\Telemetry\Actions\DispatchOverdueTelemetryReportAction;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DispatchOverdueTelemetryReport
{
    public function __construct(
        protected DispatchOverdueTelemetryReportAction $dispatchOverdueTelemetryReportAction,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    /**
     * Runs after the response is sent, so the request never waits on it.
     */
    public function terminate(Request $request, Response $response): void
    {
        try {
            $this->dispatchOverdueTelemetryReportAction->handle();
        } catch (Throwable $exception) {
            Log::debug('Pricore telemetry check failed', ['message' => $exception->getMessage()]);
        }
    }
}
