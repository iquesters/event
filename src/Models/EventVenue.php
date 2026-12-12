<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;

/** A place an organisation holds events at again and again, with its zones and seats. */
class EventVenue extends Model
{
    public const STATUS_ACTIVE = 'active';

    /** Not offered for new events any more. */
    public const STATUS_INACTIVE = 'inactive';

    protected $table = 'event_venues';

    protected $fillable = ['uid', 'organisation_id', 'name', 'address', 'city', 'maps_url', 'status', 'created_by', 'updated_by'];

    protected $attributes = ['status' => self::STATUS_ACTIVE];

    protected static function booted(): void
    {
        static::creating(fn (self $venue) => $venue->uid ??= Uid::make());
    }

    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    public function zones(): HasMany
    {
        return $this->hasMany(EventVenueZone::class, 'venue_id')->orderBy('sort')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'venue_id');
    }

    /** How many people it holds, all its zones together. */
    public function capacity(): int
    {
        return (int) $this->zones->sum(fn (EventVenueZone $zone) => $zone->capacity());
    }
}
