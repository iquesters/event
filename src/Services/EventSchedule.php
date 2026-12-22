<?php

namespace Iquesters\Event\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventDayCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Models\EventSession;
use Iquesters\Event\Models\EventSessionReservation;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventWords;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Schedule (feature pack): an event of several days, with rooms and sessions.
 *
 * - Days are made from the event's dates (one per calendar date, in the
 *   organiser's zone) and kept in step when the dates change; an organiser can
 *   rename a day, give it its own hours and a limit of people.
 * - One ticket covers every day and every session. A session with a seat limit
 *   (a 40-seat workshop) is reserved first: free, for the registrant and any of
 *   their guests, and cancelling frees the seats.
 * - The event can ask "Which days will you come?" when people register; a day
 *   with a limit then counts only those coming that day.
 * - Check-in at the entrance is per day; a limited session can also check in
 *   its reserved people at its door.
 *
 * All times are stored in UTC and shown in each viewer's own zone.
 */
class EventSchedule
{
    use Loggable;

    /** The most days one event gets from its dates. */
    public const MAX_DAYS = 31;

    public function isOn(?Event $event): bool
    {
        return EventFeatures::on($event, EventFeatures::SCHEDULE);
    }

    /** The registration form asks "Which days will you come?" (the setting is on and there is more than one day). */
    public function asksDays(?Event $event): bool
    {
        return $event !== null && $this->isOn($event) && (bool) $event->ask_days && $event->days()->count() > 1;
    }

    // ---- Days ----

    /**
     * Make the event's days from its dates: one for each calendar date from its
     * start to its end. A day already there keeps its label, hours and limit (a
     * "Day 2" label is renumbered when the dates move); a day no longer in the
     * dates goes, unless it has sessions or check-ins.
     */
    public function syncDays(Event $event): void
    {
        if (! $this->isOn($event)) {
            return;
        }
        $dates = $this->dates($event);
        $existing = $event->days()->get()->keyBy(fn (EventDay $day) => $day->date->toDateString());
        // Days someone chose (registrations keep day ids): never deleted, so no stale ids.
        $chosen = EventRegistrationDay::query()
            ->whereHas('registration', fn ($q) => $q->where('event_id', $event->id)->where('status', '!=', EventRegistration::STATUS_CANCELLED))
            ->distinct()->pluck('day_id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($event, $dates, $existing, $chosen) {
            foreach ($dates as $index => $date) {
                $label = 'Day '.($index + 1);
                $day = $existing->get($date);
                if (! $day) {
                    EventDay::create(['event_id' => $event->id, 'date' => $date, 'label' => count($dates) === 1 ? 'The day' : $label]);
                } elseif ($this->isPlainLabel($day->label) && $day->label !== $label && count($dates) > 1) {
                    $day->update(['label' => $label]);
                }
            }
            foreach ($existing as $date => $day) {
                if (! in_array($date, $dates, true) && ! in_array((int) $day->id, $chosen, true) && ! $day->sessions()->exists() && ! $day->checkIns()->exists()) {
                    $day->delete();
                }
            }
        });
    }

    /**
     * A time of the event in its own zone: the app's (foundation display_timezone, else
     * app.timezone), the same for every viewer, so the event's days are the same for all.
     * (An event stored as typed, times_utc false, is read in that zone.)
     */
    private function inEventZone(Event $event, ?\DateTimeInterface $time): ?Carbon
    {
        if ($time === null) {
            return null;
        }
        $zone = LocalTime::typedZone();

        return $event->times_utc === false
            ? Carbon::parse($time->format('Y-m-d H:i:s'), $zone)
            : Carbon::instance($time)->copy()->setTimezone($zone);
    }

    /** @return list<string> the event's calendar dates (Y-m-d), in its own zone (the same for every viewer) */
    public function dates(Event $event): array
    {
        $start = $this->inEventZone($event, $event->starts_at)->startOfDay();
        $end = $this->inEventZone($event, $event->ends_at ?? $event->starts_at)->startOfDay();
        $dates = [];
        for ($date = $start; $date->lte($end) && count($dates) < self::MAX_DAYS; $date = $date->copy()->addDay()) {
            $dates[] = $date->toDateString();
        }

        return $dates;
    }

    /** "Day 1", "The day": labels this module gave (renumbered when the dates move). */
    private function isPlainLabel(string $label): bool
    {
        return $label === 'The day' || preg_match('/^Day \d+$/', $label) === 1;
    }

    /** @return Collection<int, EventDay> */
    public function days(Event $event): Collection
    {
        return $event->days()->get();
    }

    /**
     * When a day opens (UTC): its own hours, else the event's start time on that
     * date (the first day: the event's start).
     */
    public function startsAt(EventDay $day, Event $event): Carbon
    {
        if ($day->starts_at) {
            return $day->starts_at->copy();
        }
        $first = $this->firstDate($event);

        return $this->inEventZone($event, $event->starts_at)->addDays($first ? (int) $first->diffInDays($day->date) : 0)->utc();
    }

    /** When a day closes (UTC): its own hours, else the event's end time on that date; null when the event has no end. */
    public function endsAt(EventDay $day, Event $event): ?Carbon
    {
        if ($day->ends_at) {
            return $day->ends_at->copy();
        }
        $end = $this->inEventZone($event, $event->ends_at);
        if (! $end) {
            return null;
        }
        $dates = $this->dates($event);
        $last = Carbon::parse($dates !== [] ? $dates[count($dates) - 1] : $day->date->toDateString());
        $closes = $end->copy()->subDays((int) $day->date->diffInDays($last))->utc();

        return $closes->gt($this->startsAt($day, $event)) ? $closes : null;
    }

    private function firstDate(Event $event): ?Carbon
    {
        $first = $this->dates($event)[0] ?? null;

        return $first ? Carbon::parse($first) : null;
    }

    /** The day a moment falls on (its date in the event's own zone), if the event has that day. */
    public function dayAt(Event $event, Carbon $moment): ?EventDay
    {
        return $event->days()->whereDate('date', $moment->copy()->setTimezone(LocalTime::typedZone())->toDateString())->first();
    }

    /** Today's day of the event (the organiser's date at the entrance), if any. */
    public function today(Event $event): ?EventDay
    {
        return $this->dayAt($event, now());
    }

    /** "Day 1 · Sat, 3 Jan 2027" */
    public function dayLabel(EventDay $day, Event $event): string
    {
        return $day->label.' · '.LocalTime::show($this->startsAt($day, $event), 'day');
    }

    /** "9:00 AM – 6:00 PM" (or only the start) */
    public function hoursLabel(EventDay $day, Event $event): string
    {
        $start = LocalTime::show($this->startsAt($day, $event), 'time');
        $end = $this->endsAt($day, $event);

        return $end ? $start.' – '.LocalTime::show($end, 'time') : 'From '.$start;
    }

    /** An organiser changes a day: its label, hours and limit. */
    public function saveDay(EventDay $day, array $data): EventDay
    {
        $starts = LocalTime::fromInput($data['starts_at'] ?? null);
        $ends = LocalTime::fromInput($data['ends_at'] ?? null);
        if ($starts && $ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'The day must close after it opens.']);
        }
        $old = clone $day;
        $day->update([
            'label' => trim((string) $data['label']),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'capacity' => isset($data['capacity']) && $data['capacity'] !== '' ? (int) $data['capacity'] : null,
        ]);
        $this->recordChange('event.day_changed', $day, $old, ['label', 'starts_at', 'ends_at', 'capacity'], (int) $day->event->organisation_id);
        static::logInfo('Day changed', ['event' => $day->event->uid, 'day' => $day->uid, 'by' => auth()->id()]);

        return $day;
    }

    /**
     * People coming each day (day id => people): registrations holding a place,
     * those coming in person; someone who chose days counts on those days only.
     *
     * @return array<int, int>
     */
    public function dayCounts(Event $event, ?int $exceptRegistrationId = null): array
    {
        $counts = array_fill_keys($event->days()->pluck('id')->map(fn ($id) => (int) $id)->all(), 0);
        if ($counts === []) {
            return [];
        }
        $event->registrations()
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->when($exceptRegistrationId, fn ($q) => $q->whereKeyNot($exceptRegistrationId))
            ->with('dayChoices')
            ->get()
            ->each(function (EventRegistration $registration) use (&$counts, $event) {
                $coming = $this->inPerson($registration->setRelation('event', $event));
                $chosen = $registration->dayIds() ?? array_keys($counts);
                foreach ($chosen as $id) {
                    if (isset($counts[$id])) {
                        $counts[$id] += $coming;
                    }
                }
            });

        return $counts;
    }

    /** How many of a registration's people come in person (everyone but those joining online). */
    public function inPerson(EventRegistration $registration): int
    {
        return max(0, 1 + (int) $registration->guests - $registration->onlineCount());
    }

    /**
     * The days chosen on a registration form, checked: asked only when the event
     * asks; at least one (an admin may leave it empty: every day); each with room
     * for the people coming.
     *
     * @return ?list<int> day ids; null: every day
     *
     * @throws ValidationException
     */
    public function chosenDays(Event $event, mixed $input, int $coming, ?EventRegistration $except = null, bool $admin = false): ?array
    {
        if (! $this->asksDays($event)) {
            return null;
        }
        $days = $event->days()->get()->keyBy('uid');
        $uids = collect(is_array($input) ? $input : (is_string($input) && $input !== '' ? explode(',', $input) : []))
            ->map(fn ($uid) => trim((string) $uid))
            ->filter(fn (string $uid) => $days->has($uid))
            ->unique()
            ->values();
        if ($uids->isEmpty()) {
            if ($admin) {
                return null;
            }
            throw ValidationException::withMessages(['days' => 'Choose the days you will come.']);
        }
        if ($coming > 0 && ! $admin) {
            $counts = $this->dayCounts($event, $except?->id);
            foreach ($uids as $uid) {
                $day = $days[$uid];
                if ($day->capacity === null) {
                    continue;
                }
                $left = max(0, $day->capacity - ($counts[$day->id] ?? 0));
                // Someone already coming that day keeps their places (even if the limit went down);
                // only more people than before must fit.
                $had = $except?->isActive() && $this->comesOn($except, $day) ? $this->inPerson($except->setRelation('event', $event)) : 0;
                if ($coming > $had && $left < $coming) {
                    throw ValidationException::withMessages(['days' => $left === 0
                        ? "{$day->label} is full."
                        : "{$day->label} has only {$left} ".($left === 1 ? 'place' : 'places').' left.']);
                }
            }
        }

        return $uids->map(fn (string $uid) => (int) $days[$uid]->id)->all();
    }

    /** Whether a registration comes on a day (no days chosen: every day). */
    public function comesOn(EventRegistration $registration, EventDay $day): bool
    {
        $chosen = $registration->dayIds();

        return $chosen === null || in_array((int) $day->id, $chosen, true);
    }

    /** @return list<string> the labels of the days a registration chose ([] when every day) */
    public function chosenLabels(EventRegistration $registration): array
    {
        $chosen = $registration->dayIds();
        if ($chosen === null) {
            return [];
        }

        return EventDay::query()->whereIn('id', $chosen)->orderBy('date')->pluck('label')->all();
    }

    /**
     * The registration form's "Which days will you come?": a choice for each day
     * (a full one can't be ticked); null when the event doesn't ask.
     */
    public function daysField(Event $event, bool $admin = false): ?array
    {
        if (! $this->asksDays($event)) {
            return null;
        }
        $counts = $this->dayCounts($event);
        $options = $event->days()->get()->map(function (EventDay $day) use ($counts, $event, $admin) {
            $left = $day->capacity !== null ? max(0, $day->capacity - ($counts[$day->id] ?? 0)) : null;
            $option = ['value' => $day->uid, 'label' => $this->dayLabel($day, $event)];
            if ($left === 0 && ! $admin) {
                return $option + ['disabled' => true, 'hint' => 'Full'];
            }

            return $option + ($left !== null && $left <= 20 ? ['hint' => $left === 1 ? '1 place left' : "{$left} places left"] : []);
        })->all();

        return [
            'id' => 'days',
            'label' => $admin ? 'Days they will come' : 'Which days will you come?',
            'type' => 'checkbox',
            'required' => ! $admin,
            'options' => $options,
            'helperText' => 'The '.EventWords::t('ticket').' is for every day; this tells the organisers how many people come each day.'.($admin ? ' None ticked: every day.' : ''),
        ];
    }

    /** What the last save of a record changed: these fields with their values, any other by its name only. */
    private function recordChange(string $action, EventDay|EventSession $record, EventDay|EventSession $old, array $shown, int $organisationId, ?int $by = null, array $details = []): void
    {
        $changed = array_diff(array_keys($record->getChanges()), ['updated_at', 'updated_by']);
        $changes = [];
        foreach (array_intersect($shown, $changed) as $field) {
            $changes[$field] = [$old->getAttribute($field), $record->getAttribute($field)];
        }
        EventActivity::changed($action, $record, $changes, $details + ['also_changed' => array_values(array_diff($changed, $shown)) ?: null], $organisationId, $by);
    }

    /** The registrant changes the days they come (their registration stays as it is). */
    public function changeDays(EventRegistration $registration, mixed $input): EventRegistration
    {
        $event = $registration->event;
        if (! $this->asksDays($event)) {
            throw new \DomainException('This event doesn\'t ask which days you come.');
        }
        if (! $registration->isActive()) {
            throw new \DomainException('This registration is cancelled.');
        }

        $before = $registration->dayIds();
        DB::transaction(function () use ($registration, $event, $input) {
            Event::query()->whereKey($event->id)->lockForUpdate()->first();
            $days = $this->chosenDays($event, $input, $this->inPerson($registration), $registration);
            $registration->saveDays($days);
        });
        $after = $registration->dayIds();
        if ($after !== $before) {
            EventActivity::registrationChanged($registration, $event, ['days' => [$before ?? 'Every day', $after ?? 'Every day']], [], (int) $registration->user_id ?: null);
            static::logInfo('Registration: days changed', ['event' => $event->uid, 'registration' => $registration->uid, 'by' => auth()->id()]);
        }

        return $registration;
    }

    // ---- Rooms ----

    public function saveRoom(Event $event, ?EventRoom $room, array $data): EventRoom
    {
        $values = [
            'name' => trim((string) $data['name']),
            'capacity' => isset($data['capacity']) && $data['capacity'] !== '' ? (int) $data['capacity'] : null,
            'note' => isset($data['note']) ? (trim((string) $data['note']) ?: null) : null,
        ];
        if ($room) {
            $room->update($values);
            static::logInfo('Room changed', ['event' => $event->uid, 'room' => $room->uid, 'by' => auth()->id()]);

            return $room;
        }

        $room = EventRoom::create($values + ['event_id' => $event->id, 'sort' => (int) $event->rooms()->max('sort') + 1]);
        static::logInfo('Room added', ['event' => $event->uid, 'room' => $room->uid, 'by' => auth()->id()]);

        return $room;
    }

    // ---- Sessions ----

    /**
     * Add or change a session. Its day is the event's day of its start (in the
     * organiser's zone); a start on no day of the event is refused.
     */
    public function saveSession(Event $event, ?EventSession $session, array $data, int $by): EventSession
    {
        $starts = LocalTime::fromInput($data['starts_at'] ?? null);
        $ends = LocalTime::fromInput($data['ends_at'] ?? null);
        if (! $starts) {
            throw ValidationException::withMessages(['starts_at' => 'When does it start?']);
        }
        if ($ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'It must end after it starts.']);
        }
        $this->syncDays($event);
        $day = $this->dayAt($event, $starts);
        if (! $day) {
            throw ValidationException::withMessages(['starts_at' => 'Choose a time on one of the event\'s days ('.$this->rangeLabel($event).').']);
        }
        $room = ! empty($data['room']) ? $event->rooms()->where('uid', (string) $data['room'])->first() : null;
        if (! empty($data['room']) && ! $room) {
            throw ValidationException::withMessages(['room' => 'Choose one of the event\'s rooms.']);
        }
        $capacity = isset($data['capacity']) && $data['capacity'] !== '' && $data['capacity'] !== null ? (int) $data['capacity'] : null;
        if ($session && $capacity !== null && ($reserved = $this->reservedSeats($session)) > $capacity) {
            throw ValidationException::withMessages(['capacity' => "{$reserved} seats are reserved already: the limit can't be lower."]);
        }
        $speakers = implode("\n", array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) ($data['speakers'] ?? '')) ?: []))));
        $values = [
            'day_id' => $day->id,
            'room_id' => $room?->id,
            'title' => trim((string) $data['title']),
            'description' => isset($data['description']) ? (trim((string) $data['description']) ?: null) : null,
            'speakers' => $speakers !== '' ? $speakers : null,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'capacity' => $capacity,
            'online_url' => isset($data['online_url']) ? (trim((string) $data['online_url']) ?: null) : null,
            'updated_by' => $by,
        ];
        if ($session) {
            $old = clone $session;
            $session->update($values);
            // No limit any more: nothing to reserve.
            $freed = $capacity === null ? (int) $session->reservations()->delete() : 0;
            // Its words (title, speakers, description) may name people: only that they changed.
            $this->recordChange('event.session_changed', $session, $old, ['day_id', 'room_id', 'starts_at', 'ends_at', 'capacity'], (int) $event->organisation_id, $by, ['event' => $event->uid, 'reservations_removed' => $freed ?: null]);
            static::logInfo('Session changed', ['event' => $event->uid, 'session' => $session->uid, 'by' => $by]);

            return $session;
        }

        $session = EventSession::create($values + ['event_id' => $event->id, 'created_by' => $by]);
        ActivityLog::record('event.session_created', $session, ['event' => $event->uid, 'starts_at' => $starts, 'capacity' => $capacity], (int) $event->organisation_id, $by);

        return $session;
    }

    /** "3 Jan – 5 Jan 2027" */
    private function rangeLabel(Event $event): string
    {
        $dates = $this->dates($event);
        $first = LocalTime::date($dates[0] ?? null, 'short');
        $last = LocalTime::date(end($dates) ?: null);

        return count($dates) > 1 ? $first.' – '.$last : $last;
    }

    public function reservedSeats(EventSession $session): int
    {
        return (int) $session->reservations()->sum('seats');
    }

    /**
     * Reserve seats at a limited session for a confirmed registration (its
     * registrant and up to all of their guests). Reserving again changes how many.
     *
     * @throws \DomainException with a message for the person
     */
    public function reserve(EventRegistration $registration, EventSession $session, int $seats = 1): EventSessionReservation
    {
        $this->mayReserve($registration, $session);
        $seats = max(1, min($seats, $this->peopleOf($registration)));

        $reservation = DB::transaction(function () use ($registration, $session, $seats) {
            // One at a time per session: nobody gets a seat someone else has.
            $session = EventSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $mine = $session->reservations()->where('registration_id', $registration->id)->first();
            $taken = (int) $session->reservations()->where('registration_id', '!=', $registration->id)->sum('seats');
            $left = (int) $session->capacity - $taken;
            if ($seats > $left) {
                throw new \DomainException(match (true) {
                    $left <= 0 => 'This session is full.',
                    $left === 1 => 'Only 1 seat is left.',
                    default => "Only {$left} seats are left.",
                });
            }
            if ($mine) {
                $mine->update(['seats' => $seats]);

                return $mine;
            }

            return EventSessionReservation::create(['session_id' => $session->id, 'registration_id' => $registration->id, 'seats' => $seats]);
        });
        static::logInfo('Session seats reserved', ['session' => $session->uid, 'registration' => $registration->uid, 'seats' => $seats]);

        return $reservation;
    }

    /** Free the seats a registration reserved at a session. */
    public function cancelReservation(EventRegistration $registration, EventSession $session): void
    {
        if ($session->isOver()) {
            throw new \DomainException('This session is over.');
        }
        $session->reservations()->where('registration_id', $registration->id)->delete();
        static::logInfo('Session seats given back', ['session' => $session->uid, 'registration' => $registration->uid]);
    }

    /** @throws \DomainException why a registration can't reserve at a session */
    private function mayReserve(EventRegistration $registration, EventSession $session): void
    {
        if ((int) $session->event_id !== (int) $registration->event_id) {
            throw new \DomainException('This session is for another event.');
        }
        if ($registration->status !== EventRegistration::STATUS_REGISTERED) {
            throw new \DomainException($registration->isActive()
                ? 'Seats can be reserved once your '.EventWords::t('ticket').' is confirmed.'
                : 'This registration is cancelled.');
        }
        if (! $session->isLimited()) {
            throw new \DomainException('No need to reserve: every '.EventWords::t('ticket').' holder may come.');
        }
        if ($session->isOver()) {
            throw new \DomainException('This session is over.');
        }
    }

    /** How many seats a registration may reserve: its registrant and guests. */
    public function peopleOf(EventRegistration $registration): int
    {
        return 1 + (int) $registration->guests;
    }

    // ---- What the pages and the apps show ----

    /**
     * The schedule as the event page and the apps show it: the days, each with
     * its sessions in time order. With the viewer's registration: the days they
     * come, the seats they reserved and (confirmed) the sessions' online links.
     * Null when the event has no schedule.
     */
    public function payload(Event $event, ?EventRegistration $registration = null): ?array
    {
        if (! $this->isOn($event)) {
            return null;
        }
        $days = $event->days()->get();
        $sessions = $event->sessions()->with('room')->withSum('reservations as reserved_seats', 'seats')->get();
        if ($days->isEmpty() && $sessions->isEmpty()) {
            return null;
        }
        $active = $registration?->isActive() ? $registration : null;
        $mine = $active ? EventSessionReservation::query()->where('registration_id', $active->id)->pluck('seats', 'session_id') : collect();
        $holder = $active?->status === EventRegistration::STATUS_REGISTERED;

        return [
            'days' => $days->map(fn (EventDay $day) => [
                'uid' => $day->uid,
                'label' => $day->label,
                'date' => $day->date->toDateString(),
                'starts_at' => $this->iso($this->startsAt($day, $event)),
                'ends_at' => $this->iso($this->endsAt($day, $event)),
                // The viewer comes that day (null: not registered).
                'coming' => $active ? $this->comesOn($active, $day) : null,
                'sessions' => $sessions->where('day_id', $day->id)->values()->map(fn (EventSession $s) => $this->sessionCard($s, $mine, $holder, $active))->all(),
            ])->all(),
            // The registration form asks which days; the registrant may change theirs.
            'ask_days' => $this->asksDays($event),
            'may_change_days' => $active !== null && $this->asksDays($event) && ! $event->isPast(),
            // Reserving a seat needs a confirmed registration.
            'may_reserve' => $holder,
        ];
    }

    /** One session as the pages show it. */
    public function sessionCard(EventSession $session, Collection $mine, bool $holder, ?EventRegistration $registration): array
    {
        $reserved = (int) ($session->reserved_seats ?? $this->reservedSeats($session));
        $left = $session->isLimited() ? max(0, (int) $session->capacity - $reserved) : null;

        return [
            'uid' => $session->uid,
            'title' => $session->title,
            'description' => $session->description,
            'speakers' => $session->speakerNames(),
            'starts_at' => $this->iso($session->starts_at),
            'ends_at' => $this->iso($session->ends_at),
            'room' => $session->room ? ['name' => $session->room->name, 'note' => $session->room->note] : null,
            // A seat limit: reserve first (free).
            'limited' => $session->isLimited(),
            'capacity' => $session->capacity,
            'seats_left' => $left,
            'full' => $left === 0,
            'over' => $session->isOver(),
            // The viewer's seats there (0: none).
            'reserved' => (int) ($mine[$session->id] ?? 0),
            // The most they may reserve (themselves and their guests).
            'max_seats' => $registration ? $this->peopleOf($registration) : 1,
            'has_online' => $session->online_url !== null,
            // Join online: for confirmed ticket holders only.
            'online_url' => $holder ? $session->online_url : null,
        ];
    }

    /**
     * A registration's own schedule: the sessions they reserved seats at, in time
     * order, with the day of each.
     *
     * @return list<array<string, mixed>>
     */
    public function mySchedule(EventRegistration $registration): array
    {
        $event = $registration->event;
        if (! $this->isOn($event) || ! $registration->isActive()) {
            return [];
        }
        $reservations = EventSessionReservation::query()->where('registration_id', $registration->id)->pluck('seats', 'session_id');
        if ($reservations->isEmpty()) {
            return [];
        }
        $holder = $registration->status === EventRegistration::STATUS_REGISTERED;

        return $event->sessions()->with(['room', 'day'])->whereIn('id', $reservations->keys())->get()
            ->map(fn (EventSession $s) => $this->sessionCard($s, $reservations, $holder, $registration) + ['day' => $s->day?->label])
            ->all();
    }

    private function iso(?\DateTimeInterface $time): ?string
    {
        return $time ? Carbon::parse($time)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    // ---- Check-in ----

    /**
     * Check a registration in at the entrance on a day. False when it already was
     * that day. The registration's own check-in time is its first day's.
     */
    public function checkInDay(EventRegistration $registration, EventDay $day, ?int $by = null): bool
    {
        $created = false;
        DB::transaction(function () use ($registration, $day, $by, &$created) {
            $row = EventDayCheckIn::query()->firstOrCreate(
                ['day_id' => $day->id, 'registration_id' => $registration->id],
                ['checked_in_at' => now(), 'checked_in_by' => $by],
            );
            $created = $row->wasRecentlyCreated;
            if (! $registration->checked_in_at) {
                $registration->forceFill(['checked_in_at' => $row->checked_in_at])->save();
            }
        });

        return $created;
    }

    /** When a registration was checked in on a day, if it was. */
    public function checkedInOn(EventRegistration $registration, EventDay $day): ?Carbon
    {
        $at = EventDayCheckIn::query()->where('day_id', $day->id)->where('registration_id', $registration->id)->value('checked_in_at');

        return $at ? Carbon::parse($at) : null;
    }

    /** Undo a day's check-in (the registration's own time: its first day left, else none). False: there was none. */
    public function undoDay(EventRegistration $registration, EventDay $day): bool
    {
        return DB::transaction(function () use ($registration, $day) {
            $undone = EventDayCheckIn::query()->where('day_id', $day->id)->where('registration_id', $registration->id)->delete();
            $first = EventDayCheckIn::query()->where('registration_id', $registration->id)->min('checked_in_at');
            $registration->forceFill(['checked_in_at' => $first])->save();

            return $undone > 0;
        });
    }

    /**
     * Check a registration in at a limited session's door: it must have seats
     * there. 'checked_in' | 'already' | 'no_seat'.
     */
    public function checkInSession(EventRegistration $registration, EventSession $session): string
    {
        $reservation = $session->reservations()->where('registration_id', $registration->id)->first();
        if (! $reservation) {
            return 'no_seat';
        }
        if ($reservation->checked_in_at) {
            return 'already';
        }
        $reservation->update(['checked_in_at' => now()]);

        return 'checked_in';
    }

    /** Undo a check-in at a session's door. False: there was none. */
    public function undoSession(EventRegistration $registration, EventSession $session): bool
    {
        return $session->reservations()->where('registration_id', $registration->id)->whereNotNull('checked_in_at')->update(['checked_in_at' => null]) > 0;
    }

    /**
     * People checked in each day (day id => people), registrants and guests.
     *
     * @return array<int, int>
     */
    public function dayAttendance(Event $event): array
    {
        return EventDayCheckIn::query()
            ->join('event_registrations', 'event_registrations.id', '=', 'event_day_checkins.registration_id')
            ->join('event_days', 'event_days.id', '=', 'event_day_checkins.day_id')
            ->where('event_days.event_id', $event->id)
            ->groupBy('event_day_checkins.day_id')
            ->selectRaw('event_day_checkins.day_id as day_id, SUM(1 + event_registrations.guests) as people')
            ->pluck('people', 'day_id')
            ->map(fn ($people) => (int) $people)
            ->all();
    }

    /**
     * The door's counts for a day: people of confirmed registrations coming that
     * day (in person), and of those checked in on it.
     *
     * @return array{checked_in: int, expected: int}
     */
    public function doorCountsForDay(Event $event, EventDay $day): array
    {
        $in = EventDayCheckIn::query()->where('day_id', $day->id)->pluck('registration_id')->map(fn ($id) => (int) $id)->flip();
        $counts = ['checked_in' => 0, 'expected' => 0];
        $event->registrations()->where('status', EventRegistration::STATUS_REGISTERED)->get()
            ->each(function (EventRegistration $registration) use ($event, $day, $in, &$counts) {
                $registration->setRelation('event', $event);
                $people = $this->inPerson($registration);
                if ($this->comesOn($registration, $day)) {
                    $counts['expected'] += $people;
                }
                if ($in->has((int) $registration->id)) {
                    $counts['checked_in'] += $people;
                }
            });

        return $counts;
    }

    /** @return array{checked_in: int, expected: int} seats reserved at a session, and of those checked in */
    public function doorCountsForSession(EventSession $session): array
    {
        return [
            'checked_in' => (int) $session->reservations()->whereNotNull('checked_in_at')->sum('seats'),
            'expected' => $this->reservedSeats($session),
        ];
    }

    /**
     * Where the door can check people in: each day (its entrance) and each limited
     * session (its own door, for those with seats). value => label.
     *
     * @return array<string, string>
     */
    public function doorPlaces(Event $event): array
    {
        $places = [];
        foreach ($event->days()->get() as $day) {
            $places['day:'.$day->uid] = 'Entrance · '.$this->dayLabel($day, $event);
        }
        $event->sessions()->with('room')->whereNotNull('capacity')->get()
            ->each(function (EventSession $session) use (&$places) {
                $where = $session->room ? ' · '.$session->room->name : '';
                $places['session:'.$session->uid] = 'Session · '.$session->title.' · '.LocalTime::show($session->starts_at, 'daytime').$where;
            });

        return $places;
    }

    /** The place the door opens on: today's entrance, else the next day's, else the first. */
    public function defaultDoorPlace(Event $event): ?string
    {
        $day = $this->today($event)
            ?? $event->days()->whereDate('date', '>=', now()->setTimezone(LocalTime::typedZone())->toDateString())->first()
            ?? $event->days()->first();

        return $day ? 'day:'.$day->uid : null;
    }

    /** A door place's record: an event day, a limited session, or null (not this event's). */
    public function doorPlace(Event $event, ?string $place): EventDay|EventSession|null
    {
        [$kind, $uid] = array_pad(explode(':', (string) $place, 2), 2, '');

        return match ($kind) {
            'day' => $event->days()->where('uid', $uid)->first(),
            'session' => $event->sessions()->whereNotNull('capacity')->where('uid', $uid)->first(),
            default => null,
        };
    }

    // ---- The organisers' tables ----

    public function dayRow(EventDay $day, Event $event, array $counts = [], array $attendance = []): array
    {
        $coming = $counts[$day->id] ?? 0;

        return [
            'uid' => $day->uid,
            'label' => $day->label,
            'date_label' => LocalTime::show($this->startsAt($day, $event), 'day'),
            'hours_label' => $this->hoursLabel($day, $event),
            'coming_label' => $day->capacity !== null ? "{$coming} of {$day->capacity}" : (string) $coming,
            'checked_in_label' => (string) ($attendance[$day->id] ?? 0),
            'sessions_label' => (string) $day->sessions()->count(),
            // The form's values.
            'starts_at' => $day->starts_at ? LocalTime::toInput($day->starts_at) : null,
            'ends_at' => $day->ends_at ? LocalTime::toInput($day->ends_at) : null,
            'capacity' => $day->capacity,
        ];
    }

    public function roomRow(EventRoom $room): array
    {
        return [
            'uid' => $room->uid,
            'name' => $room->name,
            'capacity' => $room->capacity,
            'capacity_label' => $room->capacity !== null ? (string) $room->capacity : '',
            'note' => $room->note,
            'sessions_label' => (string) $room->sessions()->count(),
        ];
    }

    public function sessionRow(EventSession $session): array
    {
        $session->loadMissing(['room', 'day']);
        $reserved = $this->reservedSeats($session);
        $end = $session->ends_at ? ' – '.LocalTime::show($session->ends_at, 'time') : '';

        return [
            'uid' => $session->uid,
            'title' => $session->title,
            'day_label' => $session->day?->label ?? 'No day',
            'time_label' => LocalTime::show($session->starts_at, 'time').$end,
            'room_label' => $session->room?->name ?? '',
            'speakers_label' => implode(', ', $session->speakerNames()),
            'seats_label' => $session->isLimited() ? "{$reserved} of {$session->capacity} reserved" : 'Open to all',
            'checked_in_label' => $session->isLimited() ? (string) (int) $session->reservations()->whereNotNull('checked_in_at')->sum('seats') : '',
            // The form's values.
            'starts_at' => LocalTime::toInput($session->starts_at),
            'ends_at' => LocalTime::toInput($session->ends_at),
            'room' => $session->room?->uid,
            'speakers' => $session->speakers,
            'description' => $session->description,
            'capacity' => $session->capacity,
            'online_url' => $session->online_url,
        ];
    }
}
