<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\EventVenueZone;

/**
 * A place at an event: a numbered seat, or just a zone (an open one has no
 * seat numbers). Its key is what the apps send: "{zone uid}/A/12", or "{zone uid}".
 */
final class Seat
{
    public function __construct(public readonly EventVenueZone $zone, public readonly ?string $row = null, public readonly ?int $number = null) {}

    /** @param iterable<EventVenueZone> $zones the event's */
    public static function fromKey(string $key, iterable $zones): ?self
    {
        [$uid, $row, $number] = array_pad(explode('/', trim($key), 3), 3, null);
        foreach ($zones as $zone) {
            if (strtolower((string) $zone->uid) !== strtolower($uid)) {
                continue;
            }
            if (! $zone->isNumbered()) {
                return new self($zone);
            }

            return $row !== null && ctype_digit((string) $number) && $zone->layout()->has(strtoupper($row), (int) $number)
                ? new self($zone, strtoupper($row), (int) $number)
                : null;
        }

        return null;
    }

    public function isNumbered(): bool
    {
        return $this->row !== null;
    }

    /** Its price category (its row's, else its zone's), e.g. "Gold". */
    public function category(): ?string
    {
        return $this->zone->categoryOf($this->row);
    }

    /**
     * A pass is for it: a pass for any seat (null), for its zone (the zone's uid)
     * or for its price category ("cat:Gold").
     */
    public function fits(?string $for): bool
    {
        return self::fitsFor($for, $this->zone->uid, $this->category());
    }

    /** The same for a seat known by its zone's uid and its category (e.g. from the seat map). */
    public static function fitsFor(?string $for, string $zoneUid, ?string $category): bool
    {
        $for = trim((string) $for);

        return match (true) {
            $for === '' => true,
            str_starts_with($for, 'cat:') => $category !== null && strcasecmp(substr($for, 4), $category) === 0,
            default => strtolower($for) === strtolower($zoneUid),
        };
    }

    public function isBlocked(): bool
    {
        return $this->isNumbered() && $this->zone->layout()->isBlocked($this->row, $this->number);
    }

    public function key(): string
    {
        return $this->zone->uid.($this->isNumbered() ? "/{$this->row}/{$this->number}" : '');
    }

    /** "A12"; a numbered row: "3-12"; at a table: "Table 3, seat 5"; '' in an open zone. */
    public function number(): string
    {
        return match (true) {
            ! $this->isNumbered() => '',
            $this->zone->isTables() => "Table {$this->row}, seat {$this->number}",
            ctype_digit($this->row) => "{$this->row}-{$this->number}",
            default => $this->row.$this->number,
        };
    }

    /** "Stalls A12", "Lawn". */
    public function label(): string
    {
        return trim($this->zone->name.' '.$this->number());
    }
}
