<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * A session a press changed (EventAgendaChange): before, which Undo puts back, and after, which
 * tells whether it was changed again since.
 */
class EventAgendaChangeSession extends Model
{
    use HasMetas;

    /** Only when the press moved it to another room; empty: no room. */
    public const META_BEFORE_ROOM = 'before_room_id';

    public const META_AFTER_ROOM = 'after_room_id';

    /** The session's own metas before the press, each as "before_" and its key; not there: it had none. */
    public const BEFORE = 'before_';

    protected $table = 'event_agenda_change_sessions';

    protected $fillable = ['change_id', 'session_id', 'before_status', 'after_status', 'before_starts_at', 'after_starts_at', 'before_ends_at', 'after_ends_at', 'status'];

    protected $casts = [
        'before_status' => MasterStatus::class.':'.EventAgendaSession::STATUS_LIST,
        'after_status' => MasterStatus::class.':'.EventAgendaSession::STATUS_LIST,
        'status' => MasterStatus::class.':'.EntityStatus::LIST,
        'before_starts_at' => 'datetime',
        'after_starts_at' => 'datetime',
        'before_ends_at' => 'datetime',
        'after_ends_at' => 'datetime',
    ];

    public function change(): BelongsTo
    {
        return $this->belongsTo(EventAgendaChange::class, 'change_id');
    }

    public function agendaSession(): BelongsTo
    {
        return $this->belongsTo(EventAgendaSession::class, 'session_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventAgendaChangeSessionMeta::class, 'ref_parent');
    }
}
