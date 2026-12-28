<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;

/** A room or hall of an event's venue (Schedule pack): where its sessions are. */
class EventRoom extends Model
{
    protected $table = 'event_rooms';

    protected $fillable = ['uid', 'event_id', 'name', 'capacity', 'note', 'sort'];

    protected $casts = ['capacity' => 'integer', 'sort' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $room) => $room->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function agendaSessions(): HasMany
    {
        return $this->hasMany(EventAgendaSession::class, 'room_id');
    }
}
