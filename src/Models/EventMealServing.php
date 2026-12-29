<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One scan of a pass at the food counter: scanned (created_at, created_by), then the food given
 * (given_at, given_by, with what was given in EventMealServingItem), perhaps undone. Saved by
 * MealScanRules and MealServingRules; Services\MealCounter counts what is left.
 */
class EventMealServing extends Model
{
    use HasMetas;

    /** Master data; the code works with these keys. */
    public const STATUS_LIST = 'event_meal_serving_status';

    /** Counts as nothing given, also when the person walked away. */
    public const SCANNED = 'scanned';

    public const GIVEN = 'given';

    public const UNDONE = 'undone';

    public const STATUSES = [self::SCANNED => 'Scanned', self::GIVEN => 'Given', self::UNDONE => 'Undone'];

    protected $table = 'event_meal_servings';

    protected $fillable = ['uid', 'registration_id', 'status', 'given_at', 'given_by', 'created_by', 'updated_by'];

    protected $casts = [
        'status' => MasterStatus::class.':'.self::STATUS_LIST,
        'given_at' => 'datetime',
        'given_by' => 'integer',
    ];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(EventMealServingItem::class, 'meal_serving_id')->orderBy('id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventMealServingMeta::class, 'ref_parent');
    }
}
