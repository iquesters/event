<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/** One duty of a crew member (EventCrew::DUTIES). */
class EventCrewDuty extends Model
{
    use HasMetas;

    protected $table = 'event_crew_duties';

    protected $fillable = ['crew_member_id', 'duty', 'status', 'created_by', 'updated_by'];

    protected $casts = [
        'duty' => MasterStatus::class.':'.EventCrew::DUTY_LIST,
        'status' => MasterStatus::class.':'.EventCrewMember::STATUS_LIST,
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(EventCrewMember::class, 'crew_member_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventCrewDutyMeta::class, 'ref_parent');
    }
}
