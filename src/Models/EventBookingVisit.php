<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone opened the page of an event booked on another website, or went on to that website (Services\BookingVisits). */
class EventBookingVisit extends Model
{
    public const VIEW = 'view';

    public const FORWARD = 'forward';

    public const PLACES = ['page', 'card', 'organisation', 'app'];

    public $timestamps = false;

    protected $table = 'event_booking_visits';

    protected $fillable = ['event_id', 'organisation_id', 'kind', 'place', 'device', 'booking_host', 'visitor', 'user_id', 'ip_address', 'user_agent', 'visited_at'];

    protected $casts = ['organisation_id' => 'integer', 'user_id' => 'integer', 'visited_at' => 'datetime'];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
