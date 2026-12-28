<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Seats a registration reserved at a limited session (free; cancelling frees them). */
class EventAgendaSessionReservation extends Model
{
    protected $table = 'event_agenda_session_reservations';

    protected $fillable = ['session_id', 'registration_id', 'seats', 'checked_in_at'];

    protected $casts = ['seats' => 'integer', 'checked_in_at' => 'datetime'];

    public function agendaSession(): BelongsTo
    {
        return $this->belongsTo(EventAgendaSession::class, 'session_id');
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }
}
