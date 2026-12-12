<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;

/**
 * A session of an event (Schedule pack): a talk, a workshop, a match. On one day,
 * in one room, with its speakers. Every ticket holder may come; with a seat limit
 * they reserve a seat first (free).
 */
class EventSession extends Model
{
    protected $table = 'event_sessions';

    protected $fillable = ['uid', 'event_id', 'day_id', 'room_id', 'title', 'description', 'speakers', 'starts_at', 'ends_at', 'capacity', 'online_url', 'created_by', 'updated_by'];

    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'capacity' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $session) => $session->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'day_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(EventRoom::class, 'room_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(EventSessionReservation::class, 'session_id');
    }

    /** Seats must be reserved (it has a limit). */
    public function isLimited(): bool
    {
        return $this->capacity !== null;
    }

    /** @return list<string> the speakers' names */
    public function speakerNames(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', (string) $this->speakers) ?: [])));
    }

    /** Over: its end (else its start) has passed. */
    public function isOver(): bool
    {
        return ($this->ends_at ?? $this->starts_at)->isPast();
    }
}
