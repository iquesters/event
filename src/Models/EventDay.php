<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;

/**
 * One day of an event (Schedule pack): made from the event's dates, with its own
 * label ("Day 1", "Opening day"), hours and limit, and its own check-in.
 */
class EventDay extends Model
{
    protected $table = 'event_days';

    protected $fillable = ['uid', 'event_id', 'date', 'label', 'starts_at', 'ends_at', 'capacity'];

    protected $casts = ['date' => 'date', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'capacity' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $day) => $day->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function agendaSessions(): HasMany
    {
        return $this->hasMany(EventAgendaSession::class, 'day_id');
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(EventPersonCheckIn::class, 'day_id');
    }
}
