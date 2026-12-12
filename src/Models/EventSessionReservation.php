<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Seats a registration reserved at a limited session (free; cancelling frees them). */
class EventSessionReservation extends Model
{
    protected $table = 'event_session_reservations';

    protected $fillable = ['session_id', 'registration_id', 'seats', 'checked_in_at'];

    protected $casts = ['seats' => 'integer', 'checked_in_at' => 'datetime'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'session_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }
}
