<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One backup of the whole installation (part 12b): the file on the server, how it went, and its last check. */
class BackupRun extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'verified_at' => 'datetime', 'verify_ok' => 'boolean', 'size_bytes' => 'integer'];
    }
}
