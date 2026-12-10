<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An event at a place (conference, harvest, retreat, wedding), with registration and tickets when it needs them. */
class Event extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'version'];

    protected $attributes = ['version' => 1, 'status' => 'draft', 'registration' => false, 'waitlist' => false];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'registration_closes_at' => 'datetime', 'registration' => 'boolean',
            'waitlist' => 'boolean', 'capacity' => 'integer'];
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(ChurchUnit::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(EventTicket::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(EventRegistration::class);
    }

    /** Seats taken by confirmed registrations. */
    public function seatsTaken(?string $ticketId = null): int
    {
        return (int) $this->registrations()->where('status', 'confirmed')->when($ticketId, fn ($q) => $q->where('ticket_id', $ticketId))->sum('seats');
    }
}
