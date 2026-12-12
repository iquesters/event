<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A registration checked in at the entrance on one day of the event. */
class EventDayCheckIn extends Model
{
    protected $table = 'event_day_checkins';

    protected $fillable = ['day_id', 'registration_id', 'checked_in_at', 'checked_in_by'];

    protected $casts = ['checked_in_at' => 'datetime'];

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'day_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }
}
