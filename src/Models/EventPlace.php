<?php

namespace Iquesters\Event\Models;

use Iquesters\Foundation\Support\Deploying;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Event\Support\Seat;

/** A place taken at an event: one person of a registration's, or kept for a few minutes for someone registering. */
class EventPlace extends Model
{
    protected $table = 'event_places';

    protected $fillable = ['event_id', 'zone_id', 'seat_row', 'seat_number', 'registration_id', 'person', 'held_by', 'held_until'];

    protected $casts = ['seat_number' => 'integer', 'person' => 'integer', 'held_until' => 'datetime'];

    public function zone(): BelongsTo
    {
        return $this->belongsTo(EventVenueZone::class, 'zone_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    /** Taken now: someone's, or still being kept. */
    public function scopeTaken(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNotNull('registration_id')->orWhere('held_until', '>', Deploying::clock()));
    }

    public function seat(): Seat
    {
        return new Seat($this->zone, $this->seat_row, $this->seat_number);
    }
}
