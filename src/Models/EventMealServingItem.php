<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One meal that was given (its kind: master data list "meal"), perhaps undone: to which person of
 * the pass, as in event_registration_people.position; null where the pass doesn't say who eats what.
 */
class EventMealServingItem extends Model
{
    use HasMetas;

    protected $table = 'event_meal_serving_items';

    protected $fillable = ['uid', 'meal_serving_id', 'person', 'meal', 'status', 'given_at', 'given_by', 'created_by', 'updated_by'];

    protected $casts = [
        'person' => 'integer',
        'status' => MasterStatus::class.':'.EventMealServing::STATUS_LIST,
        'given_at' => 'datetime',
        'given_by' => 'integer',
    ];

    public function serving(): BelongsTo
    {
        return $this->belongsTo(EventMealServing::class, 'meal_serving_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventMealServingItemMeta::class, 'ref_parent');
    }
}
