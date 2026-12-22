<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A day a registration comes on (Schedule pack). A registration with none comes every day. */
class EventRegistrationDay extends Model
{
    protected $table = 'event_registration_days';

    protected $fillable = ['registration_id', 'day_id'];

    protected $casts = ['day_id' => 'integer'];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'day_id');
    }
}
