<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How many of one kind of meal a registration takes (the kinds: master data list "meal"). */
class EventRegistrationMeal extends Model
{
    protected $table = 'event_registration_meals';

    protected $fillable = ['registration_id', 'meal', 'quantity'];

    protected $casts = ['quantity' => 'integer'];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }
}
