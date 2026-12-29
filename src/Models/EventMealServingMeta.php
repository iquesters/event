<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some scans at the food counter have (nothing yet). */
class EventMealServingMeta extends Model
{
    protected $table = 'event_meal_serving_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function serving(): BelongsTo
    {
        return $this->belongsTo(EventMealServing::class, 'ref_parent');
    }
}
