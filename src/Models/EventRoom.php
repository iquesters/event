<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\RecordsActivity;

/** A room or hall of an event's venue (Schedule pack): where its sessions are. */
class EventRoom extends Model
{
    use RecordsActivity;

    protected $table = 'event_rooms';

    protected $fillable = ['uid', 'event_id', 'name', 'capacity', 'note', 'sort'];

    protected $casts = ['capacity' => 'integer', 'sort' => 'integer'];

    protected string $activityName = 'event.room';

    protected array $activityFields = ['name', 'capacity'];

    protected static function booted(): void
    {
        static::creating(fn (self $room) => $room->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** Whose activity log its changes are in: its event's organisation. */
    public function activityOrganisationId(): ?int
    {
        return $this->event ? (int) $this->event->organisation_id : null;
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(EventSession::class, 'room_id');
    }
}
