<?php

namespace Iquesters\Event\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Iquesters\Event\Support\SeatLayout;
use Iquesters\Foundation\Support\Uid;

/**
 * A part of a venue (Stalls, Balcony, Lawn), a block of it: numbered seats in
 * rows, round tables with numbered chairs (its "rows" are the tables), or open
 * (so many people). People of a zone may have their own entrance (gate).
 *
 * Where it is: its venue's arrangement (Theatre, Round tables; empty = the
 * venue's only one), its floor (Ground, Balcony; empty = one floor) and its side
 * there (left, centre, right; empty = the whole width), front to back by sort.
 * Its price category (VIP, Gold) is what passes are for; rows can have their own.
 *
 * Placed by the organiser (the venue's layout editor): x, y on its floor's plan (its top-left,
 * in seat widths; null: placed by itself from its side and order), turned by an angle; rows
 * may start further in (row_offsets, "B: 1; C-D: 2" in seats) and be straight or curved.
 */
class EventVenueZone extends Model
{
    public const KIND_NUMBERED = 'numbered';

    public const KIND_OPEN = 'open';

    public const KIND_TABLES = 'tables';

    public const KINDS = [self::KIND_NUMBERED => 'Numbered seats in rows', self::KIND_TABLES => 'Round tables with chairs', self::KIND_OPEN => 'Open (no seat numbers)'];

    public const SIDES = ['left' => 'Left', 'centre' => 'Centre', 'right' => 'Right'];

    /** Its rows: curved round the stage (the default for blocks side by side) or straight. */
    public const CURVES = ['curved' => 'Curved round the stage', 'straight' => 'Straight'];

    /** The name of a venue's arrangement when it has only one. */
    public const STANDARD = 'Standard';

    /** Each zone's colour on the seat map, in order. */
    public const COLORS = ['#4f46e5', '#059669', '#d97706', '#db2777', '#0284c7', '#7c3aed', '#65a30d', '#b91c1c'];

    protected $table = 'event_venue_zones';

    protected $fillable = ['uid', 'venue_id', 'arrangement', 'name', 'gate', 'floor', 'side', 'category', 'kind', 'capacity', 'rows', 'aisles', 'blocked', 'row_categories', 'pos_x', 'pos_y', 'angle', 'row_offsets', 'curve', 'sort'];

    protected $casts = ['capacity' => 'integer', 'sort' => 'integer', 'pos_x' => 'float', 'pos_y' => 'float', 'angle' => 'integer'];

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

    /** Numbered places: seats in rows, or chairs at tables. */
    public function isNumbered(): bool
    {
        return $this->kind !== self::KIND_OPEN;
    }

    public function isTables(): bool
    {
        return $this->kind === self::KIND_TABLES;
    }

    /** Its arrangement's name ("Standard" when the venue has only one). */
    public function arrangementName(): string
    {
        return trim((string) $this->arrangement) ?: self::STANDARD;
    }

    /** The price category of a row (its own, else the zone's), e.g. "Gold". */
    public function categoryOf(?string $row = null): ?string
    {
        if ($row !== null && $this->isNumbered()) {
            $own = $this->layout()->categoryOf($row);
            if ($own !== null) {
                return $own;
            }
        }

        return trim((string) $this->category) ?: null;
    }

    /** Every category in it, the zone's own first. @return string[] */
    public function categories(): array
    {
        $all = array_filter([trim((string) $this->category) ?: null, ...($this->isNumbered() ? array_values($this->layout()->rowCategories) : [])]);

        return array_values(array_unique($all));
    }

    /** @throws InvalidArgumentException when its rows can't be read (checked when it is saved) */
    public function layout(): SeatLayout
    {
        return $this->layout ??= SeatLayout::parse($this->rows, $this->aisles, $this->blocked, $this->row_categories, $this->kind === self::KIND_NUMBERED ? $this->row_offsets : null);
    }

    /** Placed on its floor's plan by the organiser (else it is placed by itself). */
    public function isPlaced(): bool
    {
        return $this->pos_x !== null && $this->pos_y !== null;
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
