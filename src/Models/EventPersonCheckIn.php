<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One person of a pass who came: at a day's entrance (day_id), at a limited session's door
 * (agenda_session_id), or at an event without days (neither). "person" is their place on the pass,
 * as in event_registration_people.position. Undone, the row stays. Saved by Support\CheckInRules.
 */
class EventPersonCheckIn extends Model
{
    use HasMetas;

    /** Master data; the code works with these keys. */
    public const STATUS_LIST = 'event_checkin_status';

    public const CHECKED_IN = 'checked_in';

    public const UNDONE = 'undone';

    public const STATUSES = [self::CHECKED_IN => 'Checked in', self::UNDONE => 'Undone'];

    protected $table = 'event_person_checkins';

    protected $fillable = ['uid', 'registration_id', 'person', 'day_id', 'agenda_session_id', 'status', 'checked_in_at', 'checked_in_by', 'created_by', 'updated_by'];

    protected $casts = [
        'status' => MasterStatus::class.':'.self::STATUS_LIST,
        'person' => 'integer',
        'checked_in_at' => 'datetime',
        'checked_in_by' => 'integer',
    ];

    /** Those who are in: not undone. */
    public function scopeIn(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), MasterList::id(self::STATUS_LIST, self::CHECKED_IN));
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventPersonCheckInMeta::class, 'ref_parent');
    }
}
