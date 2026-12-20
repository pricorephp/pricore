<?php

namespace App\Domains\Telemetry\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ResolveInstanceIdAction
{
    private const string KEY = 'instance_id';

    public function handle(): string
    {
        $instanceId = $this->find();

        if ($instanceId !== null) {
            return $instanceId;
        }

        // Several servers may share the database: whichever inserts first wins.
        DB::table('instance_settings')->insertOrIgnore([
            'key' => self::KEY,
            'value' => Str::uuid()->toString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $instanceId = $this->find();

        if ($instanceId === null) {
            // The stored value is not a UUID: replace it.
            $instanceId = Str::uuid()->toString();

            DB::table('instance_settings')->updateOrInsert(['key' => self::KEY], ['value' => $instanceId, 'updated_at' => now()]);
        }

        return $instanceId;
    }

    private function find(): ?string
    {
        $value = DB::table('instance_settings')->where('key', self::KEY)->value('value');

        return is_string($value) && Str::isUuid($value) ? $value : null;
    }
}
