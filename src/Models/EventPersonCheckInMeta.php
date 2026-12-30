<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some check-ins have (nothing yet). */
class EventPersonCheckInMeta extends Model
{
    protected $table = 'event_person_checkin_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(EventPersonCheckIn::class, 'ref_parent');
    }
}
