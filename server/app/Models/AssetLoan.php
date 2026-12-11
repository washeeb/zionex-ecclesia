<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An item lent out, to a member or someone else, and when it came back. */
class AssetLoan extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['out_on' => 'date:Y-m-d', 'due_on' => 'date:Y-m-d', 'returned_on' => 'date:Y-m-d'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function lender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lent_by');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function borrower(): string
    {
        return $this->member ? trim("{$this->member->first_name} {$this->member->last_name}") : (string) $this->borrower_name;
    }

    public function isLate(): bool
    {
        return $this->returned_on === null && $this->due_on !== null && $this->due_on->lt(today());
    }
}
