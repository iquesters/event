<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * Someone in the crew of one event, with their duties (Support\EventCrew says what these allow).
 * Saved through the business entity event-crew (EventCrewRules). Their name and address are in
 * their account.
 */
class EventCrewMember extends Model
{
    use HasMetas;

    /** Master data. Without "deleted": foundation then really deletes a removed row. */
    public const STATUS_LIST = 'event_crew_status';

    public const ACTIVE = 'active';

    public const STATUSES = [self::ACTIVE => 'Active'];

    protected $table = 'event_crew_members';

    protected $fillable = ['uid', 'event_id', 'user_id', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.self::STATUS_LIST];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }

    public function duties(): HasMany
    {
        return $this->hasMany(EventCrewDuty::class, 'crew_member_id')->orderBy('id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventCrewMemberMeta::class, 'ref_parent');
    }
}
