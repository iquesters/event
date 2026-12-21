<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\Support\Uid;

/** One attendee's feedback on an event (one per person). */
class EventFeedbackResponse extends Model
{
    protected $table = 'event_feedback_responses';

    // wall: they agreed to show their comment on the event's screen; wall_status: waiting | shown | hidden.
    protected $fillable = ['uid', 'event_id', 'user_id', 'anonymous', 'wall', 'wall_status'];

    protected $casts = ['anonymous' => 'boolean', 'wall' => 'boolean'];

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::name());
    }

    public function answers(): HasMany
    {
        return $this->hasMany(EventFeedbackAnswer::class, 'event_feedback_response_id');
    }
}
