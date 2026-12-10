<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone on a rota on a day: asked, confirmed or declined. */
class RotaSlot extends Model
{
    use HasUuids;

    public const STATUSES = ['asked' => 'Asked', 'confirmed' => 'Confirmed', 'declined' => 'Cannot come'];

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'asked'];

    protected function casts(): array
    {
        return ['on' => 'date'];
    }

    public function rota(): BelongsTo
    {
        return $this->belongsTo(Rota::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
