<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon|null $last_synced_at
 * @property int|null $last_updated_since
 * @property int $advisories_count
 * @property Carbon|null $last_full_sync_at
 * @property Carbon|null $last_failed_at
 * @property bool $scan_pending
 * @property Carbon|null $malware_synced_at
 * @property string|null $malware_last_modified The Last-Modified header of the stored malware list
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class AdvisorySyncMetadata extends Model
{
    protected $table = 'advisory_sync_metadata';

    protected $guarded = ['id'];

    protected $casts = [
        'last_synced_at' => 'datetime',
        'last_full_sync_at' => 'datetime',
        'last_failed_at' => 'datetime',
        'scan_pending' => 'boolean',
        'malware_synced_at' => 'datetime',
    ];
}
