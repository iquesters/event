<?php

namespace Iquesters\Event\Services;

use Iquesters\Foundation\Support\Deploying;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Support\EventBooking;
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
 * - a seat decides the ticket: a ticket may be for one zone or one price
 *   category (event_tickets.zone: the zone's uid, or "cat:Gold"), so
 *   choosing a Gold seat is choosing the Gold ticket;
 * - a venue may be set up in more than one way (its arrangements: Theatre,
 *   Round tables); an event uses one (events.venue_arrangement, none: the first),
 *   with its floors, blocks side by side, rows, tables and open areas;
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

    /** How long chosen seats are kept for someone registering, when there's no time to book (EventBooking). */
    public const HOLD_MINUTES = 10;

    /** seatsLeftFor(): every seat of the event, whatever ticket it is for. */
    public const ALL_SEATS = '*';

    private static ?bool $installed = null;

    /** People choose seats at this event. */
    public function isOn(Event $event): bool
    {
        return $event->venue_id !== null && ! $event->isOnline() && ! $event->isBookedElsewhere() && self::installed()
            && EventFeatures::on($event, EventFeatures::VENUE) && $this->zones($event)->isNotEmpty();
    }

    /** @return Collection<int, EventVenueZone> the zones of the event's venue as it is set up for it (its arrangement), front to back */
    public function zones(Event $event): Collection
    {
        if (! $event->venue_id) {
            return collect();
        }
        if ($event->relationLoaded('seatingZones')) {
            return $event->getRelation('seatingZones');
        }
        $all = EventVenueZone::query()->where('venue_id', $event->venue_id)->orderBy('sort')->orderBy('id')->get();
        $arrangement = trim((string) $event->venue_arrangement) ?: $all->first()?->arrangementName();
        $zones = $all->filter(fn (EventVenueZone $z) => strcasecmp($z->arrangementName(), (string) $arrangement) === 0)->values();
        $event->setRelation('seatingZones', $zones);

        return $zones;
    }

    /**
     * Each price category's colour on the seat map: the usual names their usual
     * colours (VIP red, Gold gold, Silver grey…), others in turn.
     *
     * @param  string[]  $names
     * @return array<string, string> name => colour
     */
    public static function categoryColors(array $names): array
    {
        $known = ['vip' => '#dc2626', 'platinum' => '#0f766e', 'diamond' => '#0891b2', 'gold' => '#ca8a04', 'silver' => '#64748b', 'bronze' => '#b45309',
            'premium' => '#be185d', 'regular' => '#2563eb', 'standard' => '#2563eb', 'general' => '#16a34a', 'economy' => '#65a30d'];
        $others = ['#0891b2', '#16a34a', '#db2777', '#ea580c', '#4f46e5', '#65a30d', '#0f766e', '#b45309'];
        $out = [];
        $i = 0;
        foreach ($names as $name) {
            $out[$name] ??= $known[mb_strtolower(trim($name))] ?? $others[$i++ % count($others)];
        }

        return $out;
    }

    /**
     * A zone's place on the map: arrangement, floor, side, kind, category; where the organiser
     * placed it on its floor's plan (x, y: its top-left in seat widths; null: placed by itself),
     * its angle, and its rows straight or curved (null: as the map draws them).
     */
    private function placeOfZone(EventVenueZone $zone): array
    {
        return [
            'arrangement' => $zone->arrangementName(),
            'floor' => trim((string) $zone->floor) ?: null,
            'side' => $zone->side ?: null,
            'kind' => $zone->kind,
            'tables' => $zone->isTables(),
            'category' => $zone->categoryOf(),
            'x' => $zone->isPlaced() ? (float) $zone->pos_x : null,
            'y' => $zone->isPlaced() ? (float) $zone->pos_y : null,
            'angle' => $zone->angle ?: null,
            'curve' => $zone->curve ?: null,
        ];
    }

    /** Where an arrangement's stage is, when the organiser placed it (else null: at the front). */
    private function stageOf(?EventVenue $venue, ?string $arrangement): ?array
    {
        return $venue && $arrangement ? $venue->stage($arrangement) : null;
    }

    /** The price categories of these zones, in order, with their colours (and, for an event, their tickets' lowest price). */
    private function categoriesOf(Collection $zones, ?Collection $tickets = null): array
    {
        $names = $zones->flatMap(fn (EventVenueZone $z) => $z->categories())->unique(fn ($c) => mb_strtolower($c))->values()->all();
        $colors = self::categoryColors($names);

        return array_map(function (string $name) use ($colors, $tickets) {
            $own = $tickets?->filter(fn ($t) => strcasecmp((string) ($t['zone'] ?? ''), 'cat:'.$name) === 0);

            return array_filter([
                'name' => $name,
                'color' => $colors[$name],
                'tickets' => $own?->map(fn ($t) => ['name' => $t['name'], 'price' => $t['product']->priceNow()])->values()->all(),
            ], fn ($v) => $v !== null);
        }, $names);
    }

    /** A row's own category, when it differs from its zone's. */
    private function rowCategory(EventVenueZone $zone, string $label): ?string
    {
        $own = $zone->layout()->categoryOf($label);

        return $own !== null && $own !== $zone->categoryOf() ? $own : null;
    }

    /**
     * A venue's plan as the organiser drew it, for checking it: its zones front
     * first, each with its rows, aisles and the seats nobody can choose (no
     * event, so nothing is taken). The same shape as map().
     */
    public function venueMap(EventVenue $venue): array
    {
        return [
            'venue' => ['name' => $venue->name, 'address' => $venue->address, 'city' => $venue->city],
            'hold_minutes' => EventBooking::holdMinutes(),
            'arrangements' => EventVenues::arrangements($venue),
            // Each arrangement's stage, when placed: arrangement => stage.
            'stages' => collect(EventVenues::arrangements($venue))->mapWithKeys(fn (string $a) => [$a => $venue->stage($a)])->filter()->all(),
            'categories' => $this->categoriesOf($venue->zones),
            'zones' => $venue->zones->map(function (EventVenueZone $zone) {
                $row = [
                    'uid' => $zone->uid,
                    'name' => $zone->name,
                    'gate' => $zone->gate,
                    'color' => $zone->color(),
                    'numbered' => $zone->isNumbered(),
                    'capacity' => $zone->capacity(),
                    'left' => $zone->capacity(),
                    'tickets' => [],
                ] + $this->placeOfZone($zone);
                if (! $zone->isNumbered()) {
                    return $row;
                }
                $layout = $zone->layout();

                return $row + [
                    'aisles' => $layout->aisles,
                    'rows' => collect($layout->rows)->map(fn (int $count, $label) => array_filter([
                        'label' => (string) $label,
                        'count' => $count,
                        'blocked' => $layout->blockedIn((string) $label),
                        'category' => $this->rowCategory($zone, (string) $label),
                        'offset' => $layout->offsetOf((string) $label) ?: null,
                    ], fn ($v) => $v !== null))->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * The seat map: each zone with its tickets, how many are left and, numbered,
     * its rows (seats taken, kept back, and the viewer's own).
     *
     * @param  bool  $names  for the organisers: who sits where
     */
    public function map(Event $event, ?int $viewerId = null, bool $names = false): array
    {
        // Bookings whose time ran out let their seats go first, so they show free.
        app(EventBooking::class)->expireDue($event);
        $tickets = collect(EventProducts::tickets($event))->reject(fn ($t) => $t['bundle']);
        $taken = $this->takenPlaces($event)->groupBy('zone_id');

        $zones = $this->zones($event);

        return [
            'venue' => $event->seatingVenue ? ['name' => $event->seatingVenue->name, 'address' => $event->seatingVenue->address, 'city' => $event->seatingVenue->city] : null,
            'hold_minutes' => EventBooking::holdMinutes(),
            'arrangement' => $zones->first()?->arrangementName(),
            'stage' => $this->stageOf($event->seatingVenue, $zones->first()?->arrangementName()),
            'categories' => $this->categoriesOf($zones, $tickets),
            'zones' => $zones->map(function (EventVenueZone $zone) use ($tickets, $taken, $viewerId, $names) {
                $places = $taken->get($zone->id, collect());
                $mine = fn (EventPlace $p) => $viewerId && ((int) $p->held_by === $viewerId || (int) $p->registration?->user_id === $viewerId);
                // The tickets for seats here: for this zone, or for one of its categories.
                $categories = array_map('mb_strtolower', $zone->categories());
                $forZone = $tickets->filter(fn ($t) => ($t['zone'] ?? null) === $zone->uid
                    || (str_starts_with((string) ($t['zone'] ?? ''), 'cat:') && in_array(mb_strtolower(substr($t['zone'], 4)), $categories, true)));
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
                ] + $this->placeOfZone($zone);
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
                        'category' => $this->rowCategory($zone, (string) $label),
                        'offset' => $layout->offsetOf((string) $label) ?: null,
                    ], fn ($v) => $v !== null))->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Keep seats for the next few minutes while someone registers (their earlier
     * ones go back). Seats someone else has are left out and named.
     *
     * The time runs from the first seat chosen, as on ticket sites: changing or adding
     * seats while some are still kept keeps that time (the clock doesn't start again).
     * Only when none are kept (the first choice, or after the time ran out) does a
     * new time start (the time to book, EventBooking).
     *
     * @param  string[]  $keys
     * @return array{held: string[], taken: string[], until: ?string}
     */
    public function hold(Event $event, int $userId, array $keys): array
    {
        // An open zone's key comes once for each place there.
        $keys = array_values(array_filter(array_map('strval', $keys)));
        // Bookings whose time ran out let their seats go first.
        app(EventBooking::class)->expireDue($event);

        $result = DB::transaction(function () use ($event, $userId, $keys) {
            Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
            $this->dropStaleHolds($event);
            $mine = EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_by', $userId);
            $kept = (clone $mine)->where('held_until', '>', Deploying::clock())->min('held_until');
            $until = $kept ? Carbon::parse($kept) : now()->addMinutes(EventBooking::holdMinutes());
            $mine->delete();

            // Changing a registration: its seats are still the person's (kept with it, not
            // held again): choosing them again is fine, and they stay theirs.
            $own = EventPlace::query()->where('event_id', $event->id)->whereNotNull('registration_id')
                ->whereHas('registration', fn ($q) => $q->where('user_id', $userId))->get(['zone_id', 'seat_row', 'seat_number']);
            $ownOpen = $own->whereNull('seat_number')->countBy('zone_id')->all();

            $held = [];
            $taken = [];
            $newHold = false;
            foreach ($keys as $key) {
                $seat = Seat::fromKey($key, $this->zones($event));
                $repeat = $seat && $seat->isNumbered() && in_array($seat->key(), $held, true);
                $isOwn = $seat && ! $repeat && ($seat->isNumbered()
                    ? $own->contains(fn ($p) => (int) $p->zone_id === (int) $seat->zone->id && (string) $p->seat_row === (string) $seat->row && (int) $p->seat_number === (int) $seat->number)
                    : ($ownOpen[$seat->zone->id] ?? 0) > 0);
                if ($isOwn) {
                    if (! $seat->isNumbered()) {
                        $ownOpen[$seat->zone->id]--;
                    }
                    $held[] = $seat->key();
                } elseif ($seat && ! $seat->isBlocked() && ! $repeat && $this->isFree($event, $seat)) {
                    EventPlace::create($this->placeOf($event, $seat) + ['held_by' => $userId, 'held_until' => $until]);
                    $held[] = $seat->key();
                    $newHold = true;
                } else {
                    $taken[] = $key;
                }
            }

            // No time when every seat is already the person's own (nothing kept for a while).
            return ['held' => $held, 'taken' => $taken, 'until' => $newHold ? $until->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null];
        });

        return $result;
    }

    /**
     * The zone of each person's chosen seat, for picking their ticket: the seats
     * go to the people coming in person, in order (the registrant, then the guests).
     *
     * @param  array<int, string>  $modes  person => how they attend
     * @return array<int, array{key: string, zone: string, category: ?string}> person => their seat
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
            $out[$person] = ['key' => $seat->key(), 'zone' => $seat->zone->uid, 'category' => $seat->category()];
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
            if ($again && $again->fits($person['ticket_zone'] ?? null) && $this->claim($event, $registration, $index, $again, $userId)) {
                $this->mark($person, $again);

                continue;
            }
            $waiting[$person['ticket_zone'] ?? ''][] = $index;
        }
        unset($person);

        // Seats kept for them while choosing but not chosen now go back first, so the best
        // seats left can be theirs too (their own holds no longer stand in the way).
        if ($userId && $waiting !== []) {
            EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_by', $userId)->delete();
        }

        foreach ($waiting as $for => $indexes) {
            $for = (string) $for;
            $seats = $this->best($event, $zones, count($indexes), $for === '' ? null : $for);
            if (count($seats) < count($indexes)) {
                $where = match (true) {
                    $for === '' => '',
                    str_starts_with($for, 'cat:') => ' in '.substr($for, 4),
                    default => ' in '.$zones->firstWhere('uid', $for)?->name,
                };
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
     * attend: each person coming in person has a place, nobody else. With $seatKeys
     * (a free registration's chosen seats, one for each person coming), those seats.
     *
     * @param  ?array<int, string>  $seatKeys
     *
     * @throws \DomainException when the seats don't fit the people, or one was taken meanwhile
     */
    public function sync(EventRegistration $registration, ?array $seatKeys = null): void
    {
        $event = $registration->event;
        if (! $event || ! $registration->isActive() || ! $this->isOn($event)) {
            return;
        }
        DB::transaction(function () use ($event, $registration, $seatKeys) {
            Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
            $kept = $registration->peopleList();
            $people = $kept !== []
                ? $kept
                : array_fill(0, 1 + (int) $registration->guests, ['attend_mode' => EventRegistration::ATTEND_IN_PERSON]);
            foreach ($people as &$person) {
                $person['attend_mode'] = $registration->attendModeOf((array) $person);
                $person['ticket_zone'] = $this->zoneOfTicket($event, $person['ticket_product_id'] ?? null);
            }
            unset($person);
            foreach ($this->seatsFor($event, $seatKeys, array_column($people, 'attend_mode')) as $index => $seat) {
                $people[$index]['seat_key'] = $seat['key'];
            }
            $this->take($event, $registration, $people, $registration->user_id ? (int) $registration->user_id : null);
            if ($kept !== []) {
                $registration->savePeople(array_map(fn ($p) => array_diff_key($p, ['ticket_zone' => 1]), $people));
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

    /**
     * The best free seats a ticket is for ($for: a zone's uid, "cat:Gold", or any),
     * together when they can be: a row (a table) with room for all, else the
     * first ones free, front zones first. @return Seat[]
     */
    private function best(Event $event, Collection $zones, int $count, ?string $for = null): array
    {
        $taken = $this->takenPlaces($event);
        // Any seat: only seats no ticket of their own is for (a VIP seat stays for the VIP tickets).
        $reserved = trim((string) $for) === '' ? self::zonedFors($event) : [];
        $fits = fn (string $zoneUid, ?string $category) => Seat::fitsFor($for, $zoneUid, $category) && ! self::reservedFor($reserved, $zoneUid, $category);
        $found = [];
        foreach ($zones as $zone) {
            $inZone = $taken->where('zone_id', $zone->id);
            if (! $zone->isNumbered() && ! $fits($zone->uid, $zone->categoryOf())) {
                continue;
            }
            if (! $zone->isNumbered()) {
                $room = min($count - count($found), max(0, $zone->capacity() - $inZone->count()));
                array_push($found, ...array_fill(0, $room, new Seat($zone)));
            } else {
                $free = array_filter(array_map(fn (array $seats) => array_values(array_filter($seats, fn (Seat $s) => $fits($s->zone->uid, $s->category()))), $this->freeSeats($zone, $inZone)));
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

    /** What the event's tickets with seats of their own are for ("cat:VIP", a zone's uid). @return string[] */
    public static function zonedFors(Event $event): array
    {
        return array_values(array_unique(array_filter(array_map(fn (array $t) => trim((string) ($t['zone'] ?? '')), EventProducts::tickets($event, true)))));
    }

    /** Is a seat (its zone, its category) one that some ticket of its own is for? */
    public static function reservedFor(array $fors, string $zoneUid, ?string $category): bool
    {
        foreach ($fors as $for) {
            if (Seat::fitsFor($for, $zoneUid, $category)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The free seats and all the seats people can have, for each thing the event's tickets are for
     * ("" any seat: not one that a ticket of its own is for; "cat:Gold"; a zone's uid) and ALL_SEATS.
     * Seats the viewer keeps while registering count as free.
     *
     * @return array<string, array{0: int, 1: int}> [left, total]
     */
    public function seatsLeftFor(Event $event, ?int $viewerId = null): array
    {
        $fors = self::zonedFors($event);
        $counts = array_fill_keys([self::ALL_SEATS, '', ...$fors], [0, 0]);
        $taken = $this->takenPlaces($event)
            ->reject(fn (EventPlace $p) => $viewerId && $p->registration_id === null && (int) $p->held_by === $viewerId)
            ->groupBy('zone_id');
        foreach ($this->zones($event) as $zone) {
            $places = $taken->get($zone->id, collect());
            // Seats of one category at a time: a row, or the whole zone without numbers.
            $parts = [[$zone->categoryOf(), $zone->capacity(), $places->count()]];
            if ($zone->isNumbered()) {
                $layout = $zone->layout();
                $byRow = $places->countBy('seat_row');
                $parts = [];
                foreach ($layout->rows as $label => $count) {
                    $parts[] = [$zone->categoryOf((string) $label), $count - count($layout->blockedIn((string) $label)), (int) $byRow->get((string) $label, 0)];
                }
            }
            foreach ($parts as [$category, $total, $used]) {
                $of = array_filter($fors, fn (string $for) => Seat::fitsFor($for, $zone->uid, $category));
                foreach ([self::ALL_SEATS, ...($of ?: [''])] as $for) {
                    $counts[$for] = [$counts[$for][0] + max(0, $total - $used), $counts[$for][1] + $total];
                }
            }
        }

        return $counts;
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
        } catch (QueryException $e) {
            // Taken at the same moment (unique seat) is expected; anything else isn't.
            if (! $e instanceof UniqueConstraintViolationException) {
                static::logWarning('A seat could not be given', ['event' => $event->uid, 'registration' => $registration->uid, 'error' => $e->getMessage()]);
            }

            return false;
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
        EventPlace::query()->where($this->placeOf($event, $seat))->whereNull('registration_id')->where('held_until', '<=', Deploying::clock())->delete();

        return ! $taken->where('seat_row', $seat->row)->where('seat_number', $seat->number)->exists();
    }

    /** Seats kept for people who didn't register in time. */
    private function dropStaleHolds(Event $event): void
    {
        EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_until', '<=', Deploying::clock())->delete();
    }

    /** @return Collection<int, EventPlace> */
    private function takenPlaces(Event $event): Collection
    {
        return EventPlace::query()->taken()->with(['registration:id,user_id,name', 'registration.persons.metas'])->where('event_id', $event->id)->get();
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
        $people = $place->registration->peopleList();

        return (string) ($people[(int) $place->person]['name'] ?? $place->registration->name ?? EventWords::t('Ticket holder'));
    }

    private static function installed(): bool
    {
        return self::$installed ??= Schema::hasTable('event_places');
    }
}
