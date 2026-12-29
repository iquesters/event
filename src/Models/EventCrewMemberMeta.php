<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some crew members have (nothing yet). */
class EventCrewMemberMeta extends Model
{
    protected $table = 'event_crew_member_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function member(): BelongsTo
    {
        return $this->belongsTo(EventCrewMember::class, 'ref_parent');
    }
}
