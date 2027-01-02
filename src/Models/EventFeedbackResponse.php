<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\HasMetas;

/**
 * One time someone filled in a feedback form, finished (completed_at) or not. Anyone may, also
 * without signing in, and more than once.
 *
 * user_id is only someone who was signed in. Else there are the email and mobile they typed, and
 * matched_user_id is the account with one of these: nobody proved it is theirs (who it is in
 * words: Support\FeedbackPerson).
 */
class EventFeedbackResponse extends Model
{
    use HasMetas;

    /** Metas: the name typed, when the checkbox was ticked, where it came from, and the hash of its key until it is finished. */
    public const NAME = 'name';

    public const CONSENT_AT = 'consent_at';

    public const IP_ADDRESS = 'ip_address';

    public const USER_AGENT = 'user_agent';

    public const KEY_HASH = 'key_hash';

    protected $table = 'event_feedback_responses';

    // wall: they agreed to show their comment on the event's screen, wall_name: with their name (the organiser sees it either way); wall_status: waiting | shown | hidden.
    protected $fillable = [
        'uid', 'event_id', 'event_feedback_form_id', 'user_id', 'matched_user_id', 'email', 'phone',
        'anonymous', 'wall', 'wall_name', 'wall_status', 'completed_at',
    ];

    protected $casts = ['anonymous' => 'boolean', 'wall' => 'boolean', 'wall_name' => 'boolean', 'completed_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $response) {
            $response->uid ??= Uid::make();
        });
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(EventFeedbackForm::class, 'event_feedback_form_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }

    /** The account with the email or mobile typed. */
    public function matchedUser(): BelongsTo
    {
        return $this->belongsTo(UserModel::name(), 'matched_user_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(EventFeedbackAnswer::class, 'event_feedback_response_id');
    }

    public function metas(): HasMany
    {
        return $this->hasMany(EventFeedbackResponseMeta::class, 'ref_parent');
    }

    public function scopeFinished(Builder $query): void
    {
        $query->whereNotNull($this->qualifyColumn('completed_at'));
    }

    public function isFinished(): bool
    {
        return $this->completed_at !== null;
    }
}
