<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Casts\MasterStatus;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * A feedback form of an event (an event can have several), with its questions. Its uid is in its
 * address, /feedback/{uid}. Saved through the business entity event-feedback-form
 * (Support\FeedbackFormRules).
 */
class EventFeedbackForm extends Model
{
    use HasMetas;

    /** Master data. Without "deleted": foundation then really deletes a removed row. */
    public const STATUS_LIST = 'event_feedback_form_status';

    public const OPEN = 'open';

    public const CLOSED = 'closed';

    public const STATUSES = [self::OPEN => 'Open', self::CLOSED => 'Closed'];

    /** The form an event starts with. */
    public const FIRST_TITLE = 'Feedback';

    protected $table = 'event_feedback_forms';

    protected $fillable = ['uid', 'event_id', 'title', 'status', 'sort', 'created_by', 'updated_by'];

    protected $casts = ['status' => MasterStatus::class.':'.self::STATUS_LIST];

    protected static function booted(): void
    {
        static::creating(function (self $form) {
            $form->uid ??= Uid::make();
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function questions(): HasMany
    {
        return $this->hasMany(EventFeedbackQuestion::class)->orderBy('sort')->orderBy('id');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(EventFeedbackResponse::class);
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventFeedbackFormMeta::class, 'ref_parent');
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
