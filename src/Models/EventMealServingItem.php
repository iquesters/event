<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\System\Traits\HasMetas;

/** How many of one kind of meal were given (the kinds: master data list "meal"). */
class EventMealServingItem extends Model
{
    use HasMetas;

    protected $table = 'event_meal_serving_items';

    protected $fillable = ['meal_serving_id', 'meal', 'quantity', 'status', 'created_by', 'updated_by'];

    protected $casts = [
        'quantity' => 'integer',
        'status' => MasterStatus::class.':'.EntityStatus::LIST,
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
