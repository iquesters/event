<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\Event;

/**
 * The feature packs an event can use, and whether one is on for an event.
 *
 * Core is always on: one event, tickets with early bird, registration, the pay
 * page, the pass, check-in, emails, feedback, the public page. Every other pack
 * is switched on per event in event setup ("Choose features") and saved in the
 * event's `features` column (a list of keys). An event made before packs
 * existed has none: Core only, exactly as before.
 *
 * A pack is offered once it is built (the last value in PACKS => true); until
 * then event setup shows it as "Coming soon" and it can't be switched on. While
 * none is built, event setup has no Features step at all. Code that shows a
 * pack's step, tab or page section asks first:
 *
 *     if (EventFeatures::on($event, EventFeatures::SCHEDULE)) { … }
 *
 * Which packs are included and which are paid add-ons (charged per event, as
 * commerce products) is decided later; nothing is charged yet.
 */
final class EventFeatures
{
    public const CORE = 'core';

    /** People read "Agenda"; the key, tables and API keep the name "schedule". */
    public const SCHEDULE = 'schedule';

    public const VENUE = 'venue';

    public const SPONSORS = 'sponsors';

    public const ON_SITE = 'on_site';

    public const SCREENS = 'screens';

    public const ENGAGEMENT = 'engagement';

    public const ONLINE = 'online';

    public const MERCHANDISE = 'merchandise';

    public const STAY = 'stay';

    /** key => [label, what it holds, built yet] */
    public const PACKS = [
        self::SCHEDULE => ['Agenda', 'Several days, rooms and sessions with speakers; seats reserved at limited sessions; My agenda; check-in per day', true],
        self::VENUE => ['Venue and seating', 'Saved venues, gates, zones, numbered seats; people choose their seats', true],
        self::SPONSORS => ['Sponsors and stalls', 'Packages, applications and offers, sponsor display, free passes, stalls', false],
        self::ON_SITE => ['On-site tools', 'Phone scanner, goodies counter, event team roles, badge printing', false],
        self::SCREENS => ['Screens', 'A screen for the hall: slides, the live feedback wall, the rating and a QR to give feedback', true],
        self::ENGAGEMENT => ['Engagement', 'Reminders and WhatsApp, announcements, certificates, gallery, reports', false],
        self::ONLINE => ['Online', 'Stream links per session, online-only tier, recordings', false],
        self::MERCHANDISE => ['Merchandise', 'T-shirts, mugs and more with sizes and stock; a shop; collected at the counter', false],
        self::STAY => ['Stay', 'Rooms and nights booked with the ticket, room allotment on the pass', false],
    ];

    /** The packs organisers can switch on now. */
    public static function available(): array
    {
        return array_keys(array_filter(self::PACKS, fn (array $pack) => $pack[2]));
    }

    /** Whether a pack is on for the event (Core always is; a pack not built never is). */
    public static function on(?Event $event, string $pack): bool
    {
        if ($pack === self::CORE) {
            return true;
        }
        if (! $event || ! in_array($pack, self::available(), true)) {
            return false;
        }

        return in_array($pack, self::of($event), true);
    }

    /** The packs saved on the event (keys; Core not included): its feature_{pack} columns. */
    public static function of(?Event $event): array
    {
        if (! $event) {
            return [];
        }

        return array_values(array_filter(array_keys(self::PACKS), fn (string $key) => (bool) $event->getAttribute(self::column($key))));
    }

    /** The event's column for a pack: "feature_schedule". */
    public static function column(string $pack): string
    {
        return 'feature_'.$pack;
    }

    /**
     * What to save for the packs chosen: every pack's column, yes or no.
     *
     * @param  array<int, string>  $chosen  as fromInput() gives them
     * @return array<string, bool>
     */
    public static function columns(array $chosen): array
    {
        $columns = [];
        foreach (array_keys(self::PACKS) as $key) {
            $columns[self::column($key)] = in_array($key, $chosen, true);
        }

        return $columns;
    }

    /**
     * What to save from the form: only packs that are built (a pack not built
     * yet can't be switched on), keeping any saved before it was offered.
     */
    public static function fromInput(mixed $input, ?Event $event = null): array
    {
        $chosen = array_values(array_intersect(array_map('strval', (array) $input), self::available()));
        $kept = array_values(array_diff(self::of($event), self::available()));

        return array_values(array_unique([...$kept, ...$chosen]));
    }

    /** The "Choose features" options: Core included, the rest a switch each (not built yet: Coming soon). */
    public static function options(): array
    {
        $options = [];
        foreach (self::PACKS as $key => [$label, $hint, $built]) {
            $options[] = [
                'value' => $key,
                'label' => $built ? $label : $label.' (coming soon)',
                'hint' => $hint,
                'disabled' => ! $built,
            ];
        }

        return $options;
    }
}
