<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A member's promise to give an amount to a fund (by a date or not); gifts against it show how far it has come. */
class Pledge extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'open'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'pledged_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d'];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function fund(): BelongsTo
    {
        return $this->belongsTo(GivingFund::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function gifts(): HasMany
    {
        return $this->hasMany(Gift::class);
    }

    /** Given so far (reversals included). */
    public function given(): int
    {
        return (int) $this->gifts()->sum('amount_minor');
    }
}
