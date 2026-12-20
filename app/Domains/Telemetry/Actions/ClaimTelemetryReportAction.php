<?php

namespace App\Domains\Telemetry\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that a report is being sent, unless one was sent recently. Both the
 * scheduler and the request fallback dispatch the report, and several servers
 * may share the database: the conditional update lets only one of them win.
 */
class ClaimTelemetryReportAction
{
    public const string KEY = 'telemetry_reported_at';

    public function handle(int $hours): bool
    {
        $now = now();
        $lastReportedAt = self::lastReportedAt();

        if ($lastReportedAt === null) {
            return DB::table('instance_settings')->insertOrIgnore([
                'key' => self::KEY,
                'value' => $now->toIso8601String(),
                'created_at' => $now,
                'updated_at' => $now,
            ]) === 1;
        }

        if ($lastReportedAt->greaterThan($now->copy()->subHours($hours))) {
            return false;
        }

        return DB::table('instance_settings')
            ->where('key', self::KEY)
            ->where('value', $lastReportedAt->toIso8601String())
            ->update(['value' => $now->toIso8601String(), 'updated_at' => $now]) === 1;
    }

    public static function lastReportedAt(): ?Carbon
    {
        $value = DB::table('instance_settings')->where('key', self::KEY)->value('value');

        return is_string($value) ? Carbon::parse($value) : null;
    }
}
