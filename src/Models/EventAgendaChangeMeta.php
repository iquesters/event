<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some presses have (EventAgendaChange::META_LATER). */
class EventAgendaChangeMeta extends Model
{
    protected $table = 'event_agenda_change_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function change(): BelongsTo
    {
        return $this->belongsTo(EventAgendaChange::class, 'ref_parent');
    }
}
