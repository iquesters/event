<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Constants\EntityStatus;

/** What a feedback is complete without (EventFeedbackResponse: the metas). */
class EventFeedbackResponseMeta extends Model
{
    protected $table = 'event_feedback_response_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.EntityStatus::LIST];

    public function response(): BelongsTo
    {
        return $this->belongsTo(EventFeedbackResponse::class, 'ref_parent');
    }
}
