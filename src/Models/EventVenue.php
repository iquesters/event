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

    /** Stage shapes: at the front (an arc), a thrust stage into the seats, or in the middle (arena). */
    public const STAGE_SHAPES = ['front' => 'At the front', 'thrust' => 'Into the seats (thrust)', 'arena' => 'In the middle (arena)'];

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

    /** Where the stage is on each arrangement's plan (one row per arrangement placed). */
    public function stages(): HasMany
    {
        return $this->hasMany(EventVenueStage::class, 'venue_id');
    }

    /**
     * An arrangement's stage on its plan, when the organiser placed it: x, y (its middle, in
     * seat widths), w (its width), angle, shape (STAGE_SHAPES) and label; null: at the front.
     *
     * @return array{x: float, y: float, w: float, angle: int, shape: string, label: string}|null
     */
    public function stage(string $arrangement): ?array
    {
        $stage = $this->stages->first(fn (EventVenueStage $s) => strcasecmp($s->arrangement, $arrangement) === 0);

        return $stage ? [
            'x' => (float) $stage->x, 'y' => (float) $stage->y, 'w' => (float) $stage->w,
            'angle' => (int) $stage->angle,
            'shape' => array_key_exists($stage->shape, self::STAGE_SHAPES) ? $stage->shape : 'front',
            'label' => trim((string) $stage->label) ?: 'Stage',
        ] : null;
    }

    /** How many people it holds, all its zones together. */
    public function capacity(): int
    {
        return (int) $this->zones->sum(fn (EventVenueZone $zone) => $zone->capacity());
    }
}
