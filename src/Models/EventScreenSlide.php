<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Iquesters\Foundation\Support\Uid;

/** A slide on an event's screen for the hall (Screens pack): a heading and a short text. */
class EventScreenSlide extends Model
{
    protected $table = 'event_screen_slides';

    protected $fillable = ['uid', 'event_id', 'title', 'text', 'sort'];

    protected $casts = ['sort' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $slide) => $slide->uid ??= Uid::make());
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
