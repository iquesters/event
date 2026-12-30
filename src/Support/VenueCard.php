<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Str;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;

/**
 * What the Venues list shows of a venue, ready to read: in its row (record component
 * "venue.summary") and opened ("venue.details"). The form's own values stay as they are.
 */
final class VenueCard
{
    private const ICONS = [EventVenueZone::KIND_NUMBERED => 'chair', EventVenueZone::KIND_TABLES => 'circle', EventVenueZone::KIND_OPEN => 'users'];

    private const SEATS = [EventVenueZone::KIND_NUMBERED => 'Seats in rows', EventVenueZone::KIND_TABLES => 'Round tables', EventVenueZone::KIND_OPEN => 'No seat numbers'];

    /** For the row. */
    public static function row(EventVenue $venue): array
    {
        $zones = $venue->zones->count();

        return [
            // Its badge: a variant of user-interface's badge component.
            'status_tone' => $venue->status === EventVenue::STATUS_ACTIVE ? 'active' : 'inactive',
            'place_label' => implode(', ', array_filter([$venue->address, $venue->city])) ?: null,
            'zones_count_label' => $zones.' '.Str::plural('zone', $zones),
        ];
    }

    /**
     * What only the opened venue shows.
     *
     * @param  callable(EventVenueZone): int  $size  how many people a zone holds
     */
    public static function details(EventVenue $venue, callable $size): array
    {
        $arrangements = $venue->zones->groupBy(fn (EventVenueZone $zone) => $zone->arrangementName());

        return [
            'zones_total' => (string) $venue->zones->count(),
            // Set up in one way: nothing to say about it.
            'arrangements_label' => $arrangements->count() > 1 ? (string) $arrangements->count() : null,
            'arrangements_list' => $arrangements->map(fn ($zones, string $name) => [
                'title' => $arrangements->count() > 1 ? $name : null,
                'holds' => number_format($zones->sum($size)).' people',
                'zones' => $zones->map(fn (EventVenueZone $zone) => [
                    'icon' => self::ICONS[$zone->kind] ?? 'chair',
                    'name' => $zone->name,
                    'note' => implode(' · ', array_filter([
                        self::SEATS[$zone->kind] ?? null,
                        $zone->category,
                        $zone->floor,
                        EventVenueZone::SIDES[$zone->side] ?? null,
                        $zone->gate,
                    ])),
                    'size_label' => number_format($size($zone)),
                    'seats' => self::seats($zone),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /** How a zone's seats are set up: what its form says, only what is filled in. */
    private static function seats(EventVenueZone $zone): array
    {
        $tables = $zone->kind === EventVenueZone::KIND_TABLES;

        return collect([
            [$tables ? 'Tables and seats' : 'Rows and seats', $zone->rows],
            ['Aisle after seat', $zone->aisles],
            ['Seats nobody can choose', $zone->blocked],
            ['Rows with another category', $zone->row_categories],
            ['Rows that start further in', $zone->row_offsets],
            ['Shape of the rows', EventVenueZone::CURVES[$zone->curve] ?? null],
            ['Turned by', (float) $zone->angle ? (float) $zone->angle.'°' : null],
        ])->filter(fn (array $line) => trim((string) $line[1]) !== '')
            ->map(fn (array $line) => ['label' => $line[0], 'value' => (string) $line[1]])->values()->all();
    }
}
