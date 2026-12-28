<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some changed sessions had, or got (EventAgendaChangeSession::META_…). */
class EventAgendaChangeSessionMeta extends Model
{
    protected $table = 'event_agenda_change_session_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function changeSession(): BelongsTo
    {
        return $this->belongsTo(EventAgendaChangeSession::class, 'ref_parent');
    }
}
