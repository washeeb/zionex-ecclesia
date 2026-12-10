<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A family or household at an assembly: the members who live together, with a shared address and phone. */
class Household extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    /** Personal data: never written to the audit trail, only that it changed (Act 843). */
    public function auditRedacted(): array
    {
        return ['name', 'address', 'phone'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(Member::class);
    }
}
