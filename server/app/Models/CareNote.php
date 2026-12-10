<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A visit, call or note on a care case. Encrypted; only ever added to (a correction is a newer note). */
class CareNote extends Model
{
    use HasUuids;

    public const KINDS = ['visit' => 'Home visit', 'hospital' => 'Hospital visit', 'call' => 'Phone call', 'message' => 'Message', 'meeting' => 'Meeting',
        'note' => 'Note'];

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['body'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'happened_on' => 'date:Y-m-d'];
    }

    public function auditRedacted(): array
    {
        return ['body'];
    }

    public function writer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'written_by');
    }
}
