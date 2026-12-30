<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Str;
use Iquesters\Commerce\Support\EarlyBird;
use Iquesters\Commerce\Support\PricePhase;
use Iquesters\Event\Models\Event;
use Iquesters\Foundation\Support\LocalTime;

/**
 * What the Manage events list shows of an event, ready to read: in its row (record component
 * "event.summary") and opened ("event.details"). The form's own values stay as they are.
 */
final class EventCard
{
    /** Each status's badge: a variant of user-interface's badge component. */
    private const TONES = ['Published' => 'published', 'Draft' => 'draft', 'Cancelled' => 'cancel', 'Past' => 'inactive'];

    private const WHERE = [Event::LOCATION_IN_PERSON => 'In person', Event::LOCATION_ONLINE => 'Online', Event::LOCATION_HYBRID => 'In person and online'];

    private const FOR_LABELS = ['adults' => 'Adults', 'children' => 'Children', 'everyone' => 'Everyone'];

    /** For the row; the event comes with registered_count. */
    public static function row(Event $event): array
    {
        $registered = (int) ($event->registered_count ?? 0);

        return [
            'status_tone' => self::TONES[$event->statusLabel()] ?? 'unknown',
            'cover_url' => $event->coverUrl(),
            'place_label' => $event->isOnline() ? 'Online' : implode(', ', array_filter([$event->venue, $event->city])),
            'registered_label' => $event->isBookedElsewhere()
                ? 'Booked on '.($event->bookingHost() ?? 'another website')
                : number_format($registered).' registered',
        ];
    }

    /** What only the opened event shows; its places and agenda are read from the database. */
    public static function details(Event $event, array $agenda = []): array
    {
        $own = ! $event->isBookedElsewhere();
        $meal = $own ? EventMeals::describe($event) : null;
        $closed = $event->registrationClosedReason();
        $taken = $own ? $event->seatsTaken() : 0;

        return [
            'when_label' => self::when($event),
            'address_label' => $event->isOnline() ? null : implode(', ', array_filter([$event->address, $event->city])),
            'map_url' => $event->isOnline() ? null : $event->maps_url,
            'where_label' => self::WHERE[$event->location_type ?: Event::LOCATION_IN_PERSON] ?? null,
            'saved_venue_label' => $event->isOnline() ? null : $event->seatingVenue?->name,
            'button_label' => $own ? null : $event->booking_label,
            'price_text' => $own ? null : $event->booking_price_text,
            'visibility_label' => $event->visibility === Event::VISIBILITY_PUBLIC ? 'Everyone can see it' : 'Members only',
            'people_label' => $own ? number_format($taken) : null,
            // In person and online: the places, and who takes one, are the venue's.
            'people_title' => $event->isHybrid() ? 'Coming in person' : 'People coming',
            'places_label' => $own ? ($event->capacity === null ? 'No limit' : number_format($event->capacity)) : null,
            'registration_label' => $closed ?? ($event->registration_closes_at ? 'Open until '.$event->localClose()->format(LocalTime::style('datetime')) : 'Open'),
            'registration_tone' => $closed === null ? 'success' : 'secondary',
            'opens_label' => $event->registration_opens_at ? $event->localOpen()->format(LocalTime::style('datetime')) : null,
            'closes_label' => $event->registration_closes_at ? $event->localClose()->format(LocalTime::style('datetime')) : null,
            'tickets_list' => $own && $event->is_paid ? self::tickets($event) : [],
            'meal_label' => $meal ? $meal['label'].($meal['price'] > 0 ? ' '.EventMeals::money($meal['price']) : '').($meal['note'] !== '' ? ' ('.$meal['note'].')' : '') : null,
            'child_label' => $own && $event->is_paid ? 'Up to age '.$event->paid('child_age') : null,
            'extras' => $own ? self::extras($event) : [],
            'agenda_list' => array_map(fn (array $item) => [
                'title' => $item['title'],
                // The form's value: already the viewer's own clock.
                'when' => self::sessionTime($item['starts_at'], $item['ends_at'] ?? null),
                'fixed_label' => ! empty($item['is_fixed']) ? 'Fixed time' : null,
                'where' => implode(' · ', array_filter([$item['room'] ?? null, $item['speakers'] ?? null])) ?: null,
            ], $agenda),
            'agenda_label' => count($agenda).' '.Str::plural('item', count($agenda)),
        ];
    }

    /** "29 Dec 2026, 10:00 AM – 11:00 AM", from the form's values. */
    private static function sessionTime(?string $starts, ?string $ends): ?string
    {
        $start = LocalTime::fromInput($starts);
        if (! $start) {
            return null;
        }
        $end = LocalTime::fromInput($ends);

        return LocalTime::show($start, 'datetime').($end ? ' – '.LocalTime::show($end, LocalTime::date($end) === LocalTime::date($start) ? 'time' : 'datetime') : '');
    }

    /** "Tue, 29 Dec 2026, 10:00 AM – 5:00 PM"; the end's day too when it is another one. */
    private static function when(Event $event): ?string
    {
        if (! $event->starts_at) {
            return null;
        }
        $start = $event->localStart();
        $end = $event->localEnd();

        return $start->format('D, '.LocalTime::style('datetime')).($end === null ? '' : ' – '.$end->format($end->isSameDay($start) ? LocalTime::style('time') : 'D, '.LocalTime::style('datetime')));
    }

    private static function tickets(Event $event): array
    {
        $zones = $event->seatingVenue?->zones->pluck('name', 'uid') ?? collect();

        return array_values(array_map(function (array $t) use ($event, $zones) {
            $zone = (string) ($t['zone'] ?? '');
            $phase = PricePhase::fromArray($t['early'] ?? null);
            $early = EarlyBird::toInput($phase);

            return [
                'name' => $t['name'] ?? '',
                'price_label' => (float) ($t['price'] ?? 0) > 0 ? EventMeals::money((float) $t['price']) : 'Free',
                'early_label' => $early['early_bird'] ? 'Early bird '.EventMeals::money((float) $early['early_price']) : null,
                'early_note' => $early['early_bird'] ? ($phase->endsText() ?: null) : null,
                'note' => implode(' · ', array_filter([
                    self::FOR_LABELS[$t['for'] ?? 'everyone'] ?? null,
                    $event->isHybrid() ? (EventProducts::ATTEND_LABELS[$t['attend'] ?? 'both'] ?? null) : null,
                    ($t['includes'] ?? '') !== '' ? 'Includes '.$t['includes'] : null,
                    match (true) {
                        $zone === '' => null,
                        str_starts_with($zone, 'cat:') => substr($zone, 4).' seats',
                        default => $zones[$zone] ?? null,
                    },
                    ! empty($t['limit']) ? number_format((int) $t['limit']).' can be sold' : null,
                    ! empty($t['admin_only']) ? 'Only admins give it' : null,
                ])),
            ];
        }, EventProducts::ticketRows($event)));
    }

    /** What is switched on for it. */
    private static function extras(Event $event): array
    {
        return array_values(array_filter([
            ...array_map(fn (string $pack) => EventFeatures::PACKS[$pack][0] ?? null, EventFeatures::of($event)),
            $event->is_paid && $event->paid('with_membership', false) ? 'Membership included' : null,
            $event->is_paid && $event->paid('ask_donation', false) ? 'Asks for a donation' : null,
            $event->feedback_enabled ? ($event->feedback_anonymous ? 'Feedback (may be anonymous)' : 'Feedback') : null,
        ]));
    }
}
