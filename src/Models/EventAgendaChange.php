<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One press on "Run the agenda" (Services\AgendaRun): what was pressed for which session, and who
 * pressed it (created_by). Its sessions, before and after, are in EventAgendaChangeSession.
 * Written by a queued job a moment after the press, through the business entity
 * event-agenda-change; only Undo changes a row afterwards.
 */
class EventAgendaChange extends Model
{
    use HasMetas;

    /** Master data: what was pressed, and whether it still counts. The code works with these keys. */
    public const ACTION_LIST = 'event_agenda_action';

    public const ACTIONS = [
        'start' => 'Started',
        'end' => 'Ended',
        'start_next' => 'Started the next one',
        'time' => 'Changed the time',
        'reschedule' => 'Rescheduled',
        'cancel' => 'Cancelled',
    ];

    public const STATUS_LIST = 'event_agenda_change_status';

    public const DONE = 'done';

    public const UNDONE = 'undone';

    public const STATUSES = [self::DONE => 'Done', self::UNDONE => 'Undone'];

    /** What the organiser chose for the later sessions: move or keep. */
    public const META_LATER = 'later';

    protected $table = 'event_agenda_changes';

    protected $fillable = ['uid', 'day_id', 'room_id', 'session_id', 'action', 'status', 'created_by', 'updated_by'];

    protected $casts = [
        'action' => MasterStatus::class.':'.self::ACTION_LIST,
        'status' => MasterStatus::class.':'.self::STATUS_LIST,
    ];

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'day_id');
    }

    /** The session whose button was pressed. */
    public function agendaSession(): BelongsTo
    {
        return $this->belongsTo(EventAgendaSession::class, 'session_id');
    }

    /** Every session it changed. */
    public function sessions(): HasMany
    {
        return $this->hasMany(EventAgendaChangeSession::class, 'change_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventAgendaChangeMeta::class, 'ref_parent');
    }
}
