<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some kinds given have (nothing yet). */
class EventMealServingItemMeta extends Model
{
    protected $table = 'event_meal_serving_item_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function item(): BelongsTo
    {
        return $this->belongsTo(EventMealServingItem::class, 'ref_parent');
    }
}
