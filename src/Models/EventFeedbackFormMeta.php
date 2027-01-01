<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What only some feedback forms have (nothing yet). */
class EventFeedbackFormMeta extends Model
{
    protected $table = 'event_feedback_form_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function form(): BelongsTo
    {
        return $this->belongsTo(EventFeedbackForm::class, 'ref_parent');
    }
}
