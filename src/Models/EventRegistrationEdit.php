<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A change made to a registration: who (as an organiser or not), when, and what, one change per line. */
class EventRegistrationEdit extends Model
{
    protected $table = 'event_registration_edits';

    protected $fillable = ['registration_id', 'user_id', 'by_name', 'admin', 'what_changed'];

    protected $casts = ['user_id' => 'integer', 'admin' => 'boolean'];

    public function registration(): BelongsTo
    {
        return $this->belongsTo(EventRegistration::class, 'registration_id');
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->what_changed === null || $this->what_changed === '' ? [] : explode("\n", (string) $this->what_changed);
    }
}
