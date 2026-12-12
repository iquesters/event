<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Iquesters\Event\Support\SeatLayout;
use Iquesters\Foundation\Support\Uid;

/**
 * A part of a venue (Stalls, Balcony, Lawn): with numbered seats, or open (so
 * many people). People of a zone may have their own entrance (gate).
 */
class EventVenueZone extends Model
{
    public const KIND_NUMBERED = 'numbered';

    public const KIND_OPEN = 'open';

    public const KINDS = [self::KIND_NUMBERED => 'Numbered seats', self::KIND_OPEN => 'Open (no seat numbers)'];

    /** Each zone's colour on the seat map, in order. */
    public const COLORS = ['#4f46e5', '#059669', '#d97706', '#db2777', '#0284c7', '#7c3aed', '#65a30d', '#b91c1c'];

    protected $table = 'event_venue_zones';

    protected $fillable = ['uid', 'venue_id', 'name', 'gate', 'kind', 'capacity', 'rows', 'aisles', 'blocked', 'sort'];

    protected $casts = ['capacity' => 'integer', 'sort' => 'integer'];

    private ?SeatLayout $layout = null;

    protected static function booted(): void
    {
        static::creating(fn (self $zone) => $zone->uid ??= Uid::make());
        static::saved(fn (self $zone) => $zone->layout = null);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(EventVenue::class, 'venue_id');
    }

    public function places(): HasMany
    {
        return $this->hasMany(EventPlace::class, 'zone_id');
    }

    public function isNumbered(): bool
    {
        return $this->kind !== self::KIND_OPEN;
    }

    /** @throws InvalidArgumentException when its rows can't be read (checked when it is saved) */
    public function layout(): SeatLayout
    {
        return $this->layout ??= SeatLayout::parse($this->rows, $this->aisles, $this->blocked);
    }

    public function capacity(): int
    {
        return $this->isNumbered() ? $this->layout()->capacity() : (int) $this->capacity;
    }

    public function color(): string
    {
        return self::COLORS[(int) $this->sort % count(self::COLORS)];
    }
}
