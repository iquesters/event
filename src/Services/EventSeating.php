<?php

namespace Iquesters\Event\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventProducts;
use Iquesters\Event\Support\EventWords;
use Iquesters\Event\Support\Seat;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Seats at an event held at a saved venue (pack "Venue and seating"):
 *
 * - the seat map people choose from (map), seats kept for a few minutes while
 *   they register (hold), and their places once registered (take);
 * - a seat decides the ticket: a ticket may be for one zone (paid_settings
 *   tickets[].zone), so choosing a Balcony seat is choosing the Balcony ticket;
 * - nobody chose (the members' website, an older app, an admin adding someone,
 *   a free event): the best seats left, together, in the zone of their ticket;
 * - a cancelled registration's places are free again (release).
 *
 * Seats are for people coming in person; those joining online have none.
 * Registrations are counted one at a time (the event row is locked), and the
 * table's unique seat keeps two people off one seat in any case.
 */
class EventSeating
{
    use Loggable;

    /** How long chosen seats are kept for someone registering. */
    public const HOLD_MINUTES = 10;

    private static ?bool $installed = null;

    /** People choose seats at this event. */
    public function isOn(Event $event): bool
    {
        return $event->venue_id !== null && ! $event->isOnline() && self::installed()
            && EventFeatures::on($event, EventFeatures::VENUE) && $this->zones($event)->isNotEmpty();
    }

    /** @return Collection<int, EventVenueZone> the event's venue's zones, front to back */
    public function zones(Event $event): Collection
    {
        if (! $event->venue_id) {
            return collect();
        }

        return $event->relationLoaded('seatingZones')
            ? $event->getRelation('seatingZones')
            : tap(EventVenueZone::query()->where('venue_id', $event->venue_id)->orderBy('sort')->orderBy('id')->get(), fn ($zones) => $event->setRelation('seatingZones', $zones));
    }

    /**
     * The seat map: each zone with its tickets, how many are left and, numbered,
     * its rows (seats taken, kept back, and the viewer's own).
     *
     * @param  bool  $names  for the organisers: who sits where
     */
    public function map(Event $event, ?int $viewerId = null, bool $names = false): array
    {
        $tickets = collect(EventProducts::tickets($event))->reject(fn ($t) => $t['bundle']);
        $taken = $this->takenPlaces($event)->groupBy('zone_id');

        return [
            'venue' => $event->seatingVenue ? ['name' => $event->seatingVenue->name, 'address' => $event->seatingVenue->address, 'city' => $event->seatingVenue->city] : null,
            'hold_minutes' => self::HOLD_MINUTES,
            'zones' => $this->zones($event)->map(function (EventVenueZone $zone) use ($tickets, $taken, $viewerId, $names) {
                $places = $taken->get($zone->id, collect());
                $mine = fn (EventPlace $p) => $viewerId && ((int) $p->held_by === $viewerId || (int) $p->registration?->user_id === $viewerId);
                $forZone = $tickets->filter(fn ($t) => ($t['zone'] ?? null) === $zone->uid);
                $row = [
                    'uid' => $zone->uid,
                    'name' => $zone->name,
                    'gate' => $zone->gate,
                    'color' => $zone->color(),
                    'numbered' => $zone->isNumbered(),
                    'capacity' => $zone->capacity(),
                    'left' => max(0, $zone->capacity() - $places->count()),
                    // The tickets for seats here (none: the person's own ticket, as without seating).
                    'tickets' => $forZone->map(fn ($t) => ['name' => $t['name'], 'price' => $t['product']->priceNow()])->values()->all(),
                ];
                if (! $zone->isNumbered()) {
                    return $row + ['mine' => $places->filter($mine)->count()];
                }
                $layout = $zone->layout();
                $byRow = $places->groupBy('seat_row');

                return $row + [
                    'aisles' => $layout->aisles,
                    'rows' => collect($layout->rows)->map(fn (int $count, $label) => array_filter([
                        'label' => (string) $label,
                        'count' => $count,
                        'taken' => $byRow->get((string) $label, collect())->reject($mine)->pluck('seat_number')->sort()->values()->all(),
                        'blocked' => $layout->blockedIn((string) $label),
                        'mine' => $byRow->get((string) $label, collect())->filter($mine)->pluck('seat_number')->sort()->values()->all(),
                        'names' => $names ? $byRow->get((string) $label, collect())->mapWithKeys(fn (EventPlace $p) => [$p->seat_number => $this->whoSits($p)])->all() : null,
                    ], fn ($v) => $v !== null))->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Keep seats for the next few minutes while someone registers (their earlier
     * ones go back). Seats someone else has are left out and named.
     *
     * @param  string[]  $keys
     * @return array{held: string[], taken: string[], until: string}
     */
    public function hold(Event $event, int $userId, array $keys): array
    {
        // An open zone's key comes once for each place there.
        $keys = array_values(array_filter(array_map('strval', $keys)));
        $until = now()->addMinutes(self::HOLD_MINUTES);

        $result = DB::transaction(function () use ($event, $userId, $keys, $until) {
            Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
            $this->dropStaleHolds($event);
            EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_by', $userId)->delete();

            $held = [];
            $taken = [];
            foreach ($keys as $key) {
                $seat = Seat::fromKey($key, $this->zones($event));
                if ($seat && ! $seat->isBlocked() && ! ($seat->isNumbered() && in_array($seat->key(), $held, true)) && $this->isFree($event, $seat)) {
                    EventPlace::create($this->placeOf($event, $seat) + ['held_by' => $userId, 'held_until' => $until]);
                    $held[] = $seat->key();
                } else {
                    $taken[] = $key;
                }
            }

            return ['held' => $held, 'taken' => $taken];
        });

        return $result + ['until' => $until->copy()->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * The zone of each person's chosen seat, for picking their ticket: the seats
     * go to the people coming in person, in order (the registrant, then the guests).
     *
     * @param  array<int, string>  $modes  person => how they attend
     * @return array<int, array{key: string, zone: string}> person => their seat
     *
     * @throws \DomainException when the seats don't fit the people
     */
    public function seatsFor(Event $event, mixed $keys, array $modes, bool $lenient = false): array
    {
        if (! $this->isOn($event) || $keys === null || $keys === '' || $keys === []) {
            return [];
        }
        $keys = array_values(array_filter(array_map('strval', is_string($keys) ? (array) json_decode($keys, true) : (array) $keys)));
        $coming = array_keys(array_filter($modes, fn ($mode) => $mode !== EventRegistration::ATTEND_ONLINE));
        if (! $lenient && count($keys) !== count($coming)) {
            throw new \DomainException(count($coming) === 1 ? 'Choose one seat.' : 'Choose '.count($coming).' seats: one for each person coming.');
        }
        $out = [];
        foreach (array_slice($coming, 0, count($keys)) as $i => $person) {
            $seat = Seat::fromKey($keys[$i], $this->zones($event));
            if (! $seat || $seat->isBlocked()) {
                if ($lenient) {
                    continue;
                }
                throw new \DomainException('That seat can\'t be chosen: choose another.');
            }
            if (in_array($seat->key(), array_column($out, 'key'), true) && $seat->isNumbered()) {
                throw new \DomainException("Seat {$seat->label()} is chosen twice.");
            }
            $out[$person] = ['key' => $seat->key(), 'zone' => $seat->zone->uid];
        }

        return $out;
    }

    /**
     * Give the registration its places (inside its transaction, the event row
     * locked): the seats chosen (theirs while kept for them), else the best left
     * in the zone of each person's ticket. Each person gets seat, seat_label and gate.
     *
     * @param  array<int, array>  $people  entries of EventPaidRegistrar::people(), with ticket_zone
     *
     * @throws \DomainException when a seat was taken meanwhile or no seats are left
     */
    public function take(Event $event, EventRegistration $registration, array &$people, ?int $userId): void
    {
        if (! $this->isOn($event)) {
            return;
        }
        $this->dropStaleHolds($event);
        $kept = $this->release($registration);
        $zones = $this->zones($event);

        $waiting = [];
        foreach ($people as $index => &$person) {
            unset($person['seat'], $person['seat_label'], $person['gate']);
            if (($person['attend_mode'] ?? EventRegistration::ATTEND_IN_PERSON) === EventRegistration::ATTEND_ONLINE) {
                continue;
            }
            $seat = isset($person['seat_key']) ? Seat::fromKey($person['seat_key'], $zones) : null;
            unset($person['seat_key']);
            if ($seat) {
                if (! $this->claim($event, $registration, $index, $seat, $userId)) {
                    throw new \DomainException("Seat {$seat->label()} was just taken: choose another.");
                }
                $this->mark($person, $seat);

                continue;
            }
            // Changing a registration: a person keeps the seat they had, when it still fits their ticket.
            $again = $kept[$index] ?? null;
            if ($again && (! ($person['ticket_zone'] ?? null) || $person['ticket_zone'] === $again->zone->uid) && $this->claim($event, $registration, $index, $again, $userId)) {
                $this->mark($person, $again);

                continue;
            }
            $waiting[$person['ticket_zone'] ?? ''][] = $index;
        }
        unset($person);

        foreach ($waiting as $zoneUid => $indexes) {
            $seats = $this->best($event, $zoneUid === '' ? $zones : $zones->where('uid', $zoneUid), count($indexes));
            if (count($seats) < count($indexes)) {
                $where = $zoneUid === '' ? '' : ' in '.$zones->firstWhere('uid', $zoneUid)?->name;
                throw new \DomainException(count($seats) === 0 ? "No seats are left{$where}." : 'Only '.count($seats).' '.(count($seats) === 1 ? 'seat is' : 'seats are')." left{$where}.");
            }
            foreach ($indexes as $i => $index) {
                if (! $this->claim($event, $registration, $index, $seats[$i], $userId)) {
                    throw new \DomainException('Those seats were just taken: please try again.');
                }
                $this->mark($people[$index], $seats[$i]);
            }
        }
        static::logInfo('Seats given', ['event' => $event->uid, 'registration' => $registration->uid, 'seats' => count(array_filter(array_column($people, 'seat')))]);
    }

    /**
     * A free registration (no people list) or one whose people changed how they
     * attend: each person coming in person has a place, nobody else.
     */
    public function sync(EventRegistration $registration): void
    {
        $event = $registration->event;
        if (! $event || ! $registration->isActive() || ! $this->isOn($event)) {
            return;
        }
        DB::transaction(function () use ($event, $registration) {
            Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
            $people = is_array($registration->people) && $registration->people !== []
                ? array_values($registration->people)
                : array_fill(0, 1 + (int) $registration->guests, ['attend_mode' => EventRegistration::ATTEND_IN_PERSON]);
            foreach ($people as &$person) {
                $person['attend_mode'] = $registration->attendModeOf((array) $person);
                $person['ticket_zone'] = $this->zoneOfTicket($event, $person['ticket_product_id'] ?? null);
            }
            unset($person);
            $this->take($event, $registration, $people, $registration->user_id ? (int) $registration->user_id : null);
            if (is_array($registration->people) && $registration->people !== []) {
                $registration->forceFill(['people' => array_map(fn ($p) => array_diff_key($p, ['ticket_zone' => 1]), $people)])->saveQuietly();
            }
        });
    }

    /**
     * Its places are free again. @return array<int, Seat> what each person had
     */
    public function release(EventRegistration $registration): array
    {
        if (! self::installed()) {
            return [];
        }
        $places = EventPlace::query()->with('zone')->where('registration_id', $registration->id)->get();
        EventPlace::query()->whereKey($places->modelKeys())->delete();

        return $places->filter(fn (EventPlace $p) => $p->zone)->mapWithKeys(fn (EventPlace $p) => [(int) $p->person => $p->seat()])->all();
    }

    /** @param int[] $registrationIds cancelled all at once */
    public static function releaseAll(array $registrationIds): void
    {
        if ($registrationIds !== [] && self::installed()) {
            EventPlace::query()->whereIn('registration_id', $registrationIds)->delete();
        }
    }

    /** @return array<int, Seat> person => their place */
    public function placesOf(EventRegistration $registration): array
    {
        if (! self::installed()) {
            return [];
        }

        return EventPlace::query()->with('zone')->where('registration_id', $registration->id)->orderBy('person')->get()
            ->filter(fn (EventPlace $p) => $p->zone)
            ->mapWithKeys(fn (EventPlace $p) => [(int) $p->person => $p->seat()])->all();
    }

    /** The zone a ticket is for (a bundle: its ticket's), if any. */
    public function zoneOfTicket(Event $event, mixed $productId): ?string
    {
        foreach (EventProducts::tickets($event, true) as $ticket) {
            if ((int) $ticket['product']->id === (int) $productId) {
                return $ticket['zone'] ?? null;
            }
        }

        return null;
    }

    /** "Stalls A12 (Gate 2)" for each person, in order; [] without seats. @return array<int, string> */
    public function labels(EventRegistration $registration): array
    {
        return array_map(fn (Seat $seat) => $seat->label().($seat->zone->gate ? " ({$seat->zone->gate})" : ''), $this->placesOf($registration));
    }

    /** The best free seats, together when they can be: a row with room for all, else the first ones free. @return Seat[] */
    private function best(Event $event, Collection $zones, int $count): array
    {
        $taken = $this->takenPlaces($event);
        $found = [];
        foreach ($zones as $zone) {
            $inZone = $taken->where('zone_id', $zone->id);
            if (! $zone->isNumbered()) {
                $room = min($count - count($found), max(0, $zone->capacity() - $inZone->count()));
                array_push($found, ...array_fill(0, $room, new Seat($zone)));
            } else {
                $free = $this->freeSeats($zone, $inZone);
                $need = $count - count($found);
                $together = $this->together($zone, $free, $need);
                array_push($found, ...($together ?? array_slice(array_merge(...array_values($free) ?: [[]]), 0, $need)));
            }
            if (count($found) >= $count) {
                break;
            }
        }

        return array_slice($found, 0, $count);
    }

    /** @return array<string, Seat[]> row => its free seats, front to back */
    private function freeSeats(EventVenueZone $zone, Collection $taken): array
    {
        $layout = $zone->layout();
        $used = $taken->groupBy('seat_row')->map(fn ($p) => array_flip($p->pluck('seat_number')->all()));
        $free = [];
        foreach ($layout->rows as $label => $count) {
            for ($n = 1; $n <= $count; $n++) {
                if (! isset($used[(string) $label][$n]) && ! $layout->isBlocked((string) $label, $n)) {
                    $free[(string) $label][] = new Seat($zone, (string) $label, $n);
                }
            }
        }

        return $free;
    }

    /** So many seats side by side in one row (no aisle between), front rows first. @return ?Seat[] */
    private function together(EventVenueZone $zone, array $free, int $need): ?array
    {
        $aisles = array_flip($zone->layout()->aisles);
        foreach ($free as $seats) {
            $run = [];
            foreach ($seats as $seat) {
                $last = end($run);
                $run = $last && $seat->number === $last->number + 1 && ! isset($aisles[$last->number]) ? [...$run, $seat] : [$seat];
                if (count($run) === $need) {
                    return $run;
                }
            }
        }

        return null;
    }

    /** The seat becomes the person's: free, or kept for this person. */
    private function claim(Event $event, EventRegistration $registration, int $person, Seat $seat, ?int $userId): bool
    {
        $mine = fn ($q) => $q->whereNull('registration_id')->where('held_by', $userId);
        if (! $seat->isNumbered()) {
            $hold = $userId ? EventPlace::query()->where('event_id', $event->id)->where('zone_id', $seat->zone->id)->where($mine)->first() : null;
            if (! $hold && ! $this->isFree($event, $seat)) {
                return false;
            }
        } else {
            $hold = EventPlace::query()->where($this->placeOf($event, $seat))->first();
            if ($hold && ! ($userId && $hold->registration_id === null && (int) $hold->held_by === $userId)) {
                return false;
            }
        }
        try {
            $values = ['registration_id' => $registration->id, 'person' => $person, 'held_by' => null, 'held_until' => null];
            $hold ? $hold->update($values) : EventPlace::create($this->placeOf($event, $seat) + $values);
        } catch (QueryException) {
            return false; // taken at the same moment (unique seat)
        }

        return true;
    }

    private function isFree(Event $event, Seat $seat): bool
    {
        $taken = EventPlace::query()->taken()->where('event_id', $event->id)->where('zone_id', $seat->zone->id);
        if (! $seat->isNumbered()) {
            return $taken->count() < $seat->zone->capacity();
        }
        // A kept seat whose time is up is free: its row goes.
        EventPlace::query()->where($this->placeOf($event, $seat))->whereNull('registration_id')->where('held_until', '<=', now())->delete();

        return ! $taken->where('seat_row', $seat->row)->where('seat_number', $seat->number)->exists();
    }

    /** Seats kept for people who didn't register in time. */
    private function dropStaleHolds(Event $event): void
    {
        EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_until', '<=', now())->delete();
    }

    /** @return Collection<int, EventPlace> */
    private function takenPlaces(Event $event): Collection
    {
        return EventPlace::query()->taken()->with('registration:id,user_id,name,people')->where('event_id', $event->id)->get();
    }

    private function placeOf(Event $event, Seat $seat): array
    {
        return ['event_id' => $event->id, 'zone_id' => $seat->zone->id, 'seat_row' => $seat->row, 'seat_number' => $seat->number];
    }

    private function mark(array &$person, Seat $seat): void
    {
        $person['seat'] = $seat->key();
        $person['seat_label'] = $seat->label();
        $person['gate'] = $seat->zone->gate;
    }

    private function whoSits(EventPlace $place): string
    {
        if (! $place->registration) {
            return 'Kept for someone registering';
        }
        $people = array_values((array) $place->registration->people);

        return (string) ($people[(int) $place->person]['name'] ?? $place->registration->name ?? EventWords::t('Ticket holder'));
    }

    private static function installed(): bool
    {
        return self::$installed ??= Schema::hasTable('event_places');
    }
}
