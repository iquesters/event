<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Support\LocalTime;

/** The people of a pass, a row for each, as check-in and the food counter show them. */
final class PassPeople
{
    /**
     * Everyone on the pass by their place on it (0: who registered). A free pass keeps only that
     * one's name: the others are "Guest 1", "Guest 2".
     *
     * @return array<int, array{name: string, detail: string, meal: ?string}>
     */
    public static function of(EventRegistration $registration): array
    {
        $kept = $registration->peopleList();
        $seats = app(EventSeating::class)->labels($registration);
        $people = [];
        for ($i = 0; $i <= (int) $registration->guests; $i++) {
            $person = $kept[$i] ?? [];
            $online = $registration->event?->isHybrid() && $registration->attendModeOf($person) === EventRegistration::ATTEND_ONLINE;
            $people[$i] = [
                'name' => trim((string) ($person['name'] ?? '')) ?: ($i === 0 ? (string) $registration->displayName() : 'Guest '.$i),
                // Where they sit, and their entrance: "Stalls A12 (Gate 2)".
                'detail' => implode(' · ', array_filter([$online ? 'Online' : null, $seats[$i] ?? null])),
                'meal' => $person['meal'] ?? null,
            ];
        }

        return $people;
    }

    public static function count(EventRegistration $registration): string
    {
        $people = 1 + (int) $registration->guests;

        return $people.($people === 1 ? ' person' : ' people');
    }

    /** "Checked in 3 Jan, 1:05 PM", in the viewer's own time. */
    public static function done(string $what, \DateTimeInterface $at): string
    {
        return $what.' '.self::time($at, 'shorttime');
    }

    /**
     * A time as crew read it: in the viewer's zone and date format, always with AM or PM. A browser
     * in British English says "24-hour" also on a phone whose clock shows AM and PM.
     */
    public static function time(\DateTimeInterface $at, string $style): string
    {
        return LocalTime::format($at, str_replace('H:i', 'g:i A', LocalTime::style($style)));
    }

    /**
     * Those still to come first, then who is done, then those with nothing to do here.
     *
     * @param  list<array<string, mixed>>  $rows  "done": when; "none": why there is nothing to do
     * @return list<array<string, mixed>>
     */
    public static function sorted(array $rows): array
    {
        $place = fn (array $row) => $row['done'] ? 1 : ($row['none'] ? 2 : 0);
        usort($rows, fn (array $a, array $b) => $place($a) <=> $place($b));

        return $rows;
    }
}
