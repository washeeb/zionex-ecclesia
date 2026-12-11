<?php

namespace App\Models;

use App\Domain\Numbers;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An item of church property or equipment at a place (part 9a): who keeps it, its condition, loans and history. */
class Asset extends Model
{
    use HasUuids;

    public const KINDS = ['instrument' => 'Musical instrument', 'sound' => 'Sound, media and lighting', 'furniture' => 'Furniture and fittings',
        'vehicle' => 'Vehicle', 'building' => 'Building or land', 'office' => 'Office and computers', 'kitchen' => 'Kitchen and catering', 'other' => 'Other'];

    public const CONDITIONS = ['good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'broken' => 'Broken'];

    public const STATUSES = ['in_use' => 'In use', 'on_loan' => 'Lent out', 'in_repair' => 'Being repaired', 'disposed' => 'Let go'];

    public const DISPOSALS = ['sold' => 'Sold', 'given' => 'Given away', 'scrapped' => 'Scrapped', 'lost' => 'Lost', 'stolen' => 'Stolen'];

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'in_use', 'condition' => 'good', 'kind' => 'other'];

    /** Its number from the church's counter (COP-AS000001), taken inside the save's transaction. */
    protected static function booted(): void
    {
        static::creating(function (self $a) {
            $a->number ??= Numbers::next($a->church_id, 'asset', 'AS');
        });
    }

    protected function casts(): array
    {
        return ['bought_on' => 'date:Y-m-d', 'disposed_on' => 'date:Y-m-d', 'cost_minor' => 'integer', 'disposed_for_minor' => 'integer', 'life_years' => 'integer'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function keeper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'keeper_id');
    }

    public function loans(): HasMany
    {
        return $this->hasMany(AssetLoan::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AssetEvent::class);
    }
}
