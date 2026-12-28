<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some sessions have (EventAgendaSession::META_…). */
class EventAgendaSessionMeta extends Model
{
    protected $table = 'event_agenda_session_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function agendaSession(): BelongsTo
    {
        return $this->belongsTo(EventAgendaSession::class, 'ref_parent');
    }
}
