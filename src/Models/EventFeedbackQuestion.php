<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Event\Support\RatingStyle;

/** A question of a feedback form (event_id: as the form has it, for the version before this one). */
class EventFeedbackQuestion extends Model
{
    public const TYPE_RATING = 'rating';

    public const TYPE_YES_NO = 'yes_no';

    public const TYPE_TEXT = 'text';

    protected $table = 'event_feedback_questions';

    protected $fillable = ['event_id', 'event_feedback_form_id', 'type', 'rating_style', 'title', 'description', 'required', 'sort'];

    protected $casts = ['required' => 'boolean'];

    /** How a rating looks (RatingStyle); empty, e.g. from the version before this one: stars. */
    public function ratingStyle(): string
    {
        return $this->rating_style ?: RatingStyle::STARS;
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(EventFeedbackForm::class, 'event_feedback_form_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(EventFeedbackAnswer::class, 'event_feedback_question_id');
    }
}
