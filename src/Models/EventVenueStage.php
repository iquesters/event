<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Where the organiser put the stage on one arrangement's plan of a venue. */
class EventVenueStage extends Model
{
    protected $table = 'event_venue_stages';

    protected $fillable = ['venue_id', 'arrangement', 'x', 'y', 'w', 'angle', 'shape', 'label'];

    protected $casts = ['x' => 'float', 'y' => 'float', 'w' => 'float', 'angle' => 'integer'];

    public function venue(): BelongsTo
    {
        return $this->belongsTo(EventVenue::class, 'venue_id');
    }
}
