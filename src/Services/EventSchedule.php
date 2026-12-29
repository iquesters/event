<?php

namespace Iquesters\Event\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventAgendaSessionReservation;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventDayCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventWords;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityRecords;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Agenda (feature pack "schedule"): an event of several days, with rooms and sessions.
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
 * - The event form's Agenda step saves its sessions through the business entity
 *   event-agenda (saveAgenda()); running them on the day is AgendaRun.
 *
 * All times are stored in UTC and shown in each viewer's own zone.
 */
class EventSchedule
{
    use Loggable;

    /** The most days one event gets from its dates. */
    public const MAX_DAYS = 31;

    /** The most sessions in the event form's Agenda step: a form with a picture holds 1,000 values. */
    public const MAX_ROWS = 60;

    private const CHANGED = 'The agenda changed meanwhile. Open the event again.';

    private const STARTED = 'Sessions of this event were started already, so it can\'t move to another date.';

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
                if (! in_array($date, $dates, true) && ! in_array((int) $day->id, $chosen, true) && ! $day->agendaSessions()->exists() && ! $day->checkIns()->exists()) {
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

    // ---- Sessions ----

    /**
     * What an organiser typed for a session on Days and sessions, checked, as it is saved. Its day is
     * the event's day of its start (in the organiser's zone); a start on no day of the event is
     * refused, and so is a new time before the event's start or after its end.
     *
     * @param  ?EventAgendaSession  $session  as it is; null: a new one
     * @return array<string, mixed> its columns
     *
     * @throws ValidationException
     */
    public function sessionValues(Event $event, ?EventAgendaSession $session, array $input): array
    {
        $data = Validator::validate($input, [
            'title' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date'],
            'room' => ['nullable', 'string', 'max:40'],
            'speakers' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'online_url' => ['nullable', 'url', 'max:500'],
            'is_fixed' => ['nullable', 'boolean'],
        ]);
        $starts = LocalTime::fromInput($data['starts_at'] ?? null);
        $ends = LocalTime::fromInput($data['ends_at'] ?? null);
        if (! $starts) {
            throw ValidationException::withMessages(['starts_at' => 'When does it start?']);
        }
        if ($ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'It must end after it starts.']);
        }
        // One whose start stays keeps its day, also past midnight.
        $day = $session?->day && $this->sameTime($session->starts_at, $starts) ? $session->day : $this->dayAt($event, $starts);
        if (! $day) {
            throw ValidationException::withMessages(['starts_at' => 'Choose a time on one of the event\'s days ('.$this->rangeLabel($event).').']);
        }
        $outside = array_filter([
            'starts_at' => $session && $this->sameTime($session->starts_at, $starts) ? null : $this->startsOutside($event, $starts),
            'ends_at' => $session && $this->sameTime($session->ends_at, $ends) ? null : $this->endsOutside($event, $ends),
        ]);
        if ($outside) {
            throw ValidationException::withMessages($outside);
        }
        $room = ! empty($data['room']) ? $event->rooms()->where('uid', (string) $data['room'])->first() : null;
        if (! empty($data['room']) && ! $room) {
            throw ValidationException::withMessages(['room' => 'Choose one of the event\'s rooms.']);
        }
        $capacity = isset($data['capacity']) && $data['capacity'] !== '' && $data['capacity'] !== null ? (int) $data['capacity'] : null;
        if ($session && $capacity !== null && ($reserved = $this->reservedSeats($session)) > $capacity) {
            throw ValidationException::withMessages(['capacity' => "{$reserved} seats are reserved already: the limit can't be lower."]);
        }

        return [
            'day_id' => $day->id,
            'room_id' => $room?->id,
            'title' => trim((string) $data['title']),
            'description' => isset($data['description']) ? (trim((string) $data['description']) ?: null) : null,
            'speakers' => $this->names($data['speakers'] ?? null),
            'starts_at' => $starts,
            'ends_at' => $ends,
            'capacity' => $capacity,
            'online_url' => isset($data['online_url']) ? (trim((string) $data['online_url']) ?: null) : null,
            'is_fixed' => (bool) ($data['is_fixed'] ?? $session?->is_fixed ?? false),
        ];
    }

    /** Names typed with commas or on lines of their own, as they are saved: one a line. */
    private function names(?string $typed): ?string
    {
        return implode("\n", array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) $typed) ?: []))) ?: null;
    }

    /** The same minute: a form knows no seconds. */
    public function sameTime(?Carbon $one, ?Carbon $other): bool
    {
        return $one?->format('Y-m-d H:i') === $other?->format('Y-m-d H:i');
    }

    /** Why a session can't be deleted (it was started, people reserved seats at it, or a press is still being written); null: it can. */
    public function mayDelete(EventAgendaSession $session): ?string
    {
        $reason = match (true) {
            $session->wasStarted() => "{$session->title} has been started, so it can't be deleted.",
            $this->reservedSeats($session) > 0 => "People reserved seats at {$session->title}, so it can't be deleted.",
            default => null,
        };
        if (! $reason && AgendaBoard::isWriting($session->event)) {
            return AgendaRun::WAIT;
        }
        $cancellable = in_array($session->pressed(), [EventAgendaSession::STATUS_PLANNED, EventAgendaSession::STATUS_LIVE], true);

        return $reason && $cancellable ? $reason.' Cancel it instead.' : $reason;
    }

    /** Why a session can't start then; null: it can. Only while the agenda is written: on the day everything may move past the end. */
    private function startsOutside(Event $event, Carbon $starts): ?string
    {
        $opens = $this->inEventZone($event, $event->starts_at)->startOfMinute();
        $closes = $this->inEventZone($event, $event->ends_at);

        return match (true) {
            $starts->lt($opens) => 'The event starts at '.LocalTime::show($opens, 'time').'. Choose that time or later.',
            $closes && $starts->gte($closes) => $this->afterTheEnd($closes),
            default => null,
        };
    }

    /** The same for its end. An event without an end: any. */
    private function endsOutside(Event $event, ?Carbon $ends): ?string
    {
        $closes = $this->inEventZone($event, $event->ends_at);

        return $ends && $closes && $ends->gt($closes) ? $this->afterTheEnd($closes) : null;
    }

    private function afterTheEnd(Carbon $closes): string
    {
        return 'The event ends at '.LocalTime::show($closes, 'time').'. Choose that time or earlier.';
    }

    /** "3 Jan – 5 Jan 2027" */
    public function rangeLabel(Event $event): string
    {
        $dates = $this->dates($event);
        $first = LocalTime::date($dates[0] ?? null, 'short');
        $last = LocalTime::date(end($dates) ?: null);

        return count($dates) > 1 ? $first.' – '.$last : $last;
    }

    public function reservedSeats(EventAgendaSession $session): int
    {
        return (int) $session->reservations()->sum('seats');
    }

    /**
     * Reserve seats at a limited session for a confirmed registration (its
     * registrant and up to all of their guests). Reserving again changes how many.
     *
     * @throws \DomainException with a message for the person
     */
    public function reserve(EventRegistration $registration, EventAgendaSession $session, int $seats = 1): EventAgendaSessionReservation
    {
        $this->mayReserve($registration, $session);
        $seats = max(1, min($seats, $this->peopleOf($registration)));

        $reservation = DB::transaction(function () use ($registration, $session, $seats) {
            // One at a time per session: nobody gets a seat someone else has.
            $session = EventAgendaSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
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

            return EventAgendaSessionReservation::create(['session_id' => $session->id, 'registration_id' => $registration->id, 'seats' => $seats]);
        });
        static::logInfo('Session seats reserved', ['session' => $session->uid, 'registration' => $registration->uid, 'seats' => $seats]);

        return $reservation;
    }

    /** Free the seats a registration reserved at a session. */
    public function cancelReservation(EventRegistration $registration, EventAgendaSession $session): void
    {
        $this->refuseOver($session);
        $session->reservations()->where('registration_id', $registration->id)->delete();
        static::logInfo('Session seats given back', ['session' => $session->uid, 'registration' => $registration->uid]);
    }

    /** @throws \DomainException when nobody can come to the session any more */
    private function refuseOver(EventAgendaSession $session): void
    {
        if ($session->isOver()) {
            throw new \DomainException($session->pressed() === EventAgendaSession::STATUS_CANCELLED ? 'This session is cancelled.' : 'This session is over.');
        }
    }

    /** @throws \DomainException why a registration can't reserve at a session */
    private function mayReserve(EventRegistration $registration, EventAgendaSession $session): void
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
        $this->refuseOver($session);
    }

    /** How many seats a registration may reserve: its registrant and guests. */
    public function peopleOf(EventRegistration $registration): int
    {
        return 1 + (int) $registration->guests;
    }

    // ---- The agenda as a whole ----

    /**
     * The event's sessions in time order, each knowing when it is expected to end and whether its
     * room is run by hand that day (EventAgendaSession::state()).
     *
     * @return Collection<int, EventAgendaSession>
     */
    public function agenda(Event $event): Collection
    {
        $sessions = $event->agendaSessions()->with(['room', 'metas'])->withSum('reservations as reserved_seats', 'seats')->get();
        $closes = $event->days()->get()->mapWithKeys(fn (EventDay $day) => [$day->id => $this->endsAt($day, $event)]);

        foreach ($sessions->groupBy(fn (EventAgendaSession $session) => $session->day_id.'|'.$session->room_id) as $room) {
            $started = $room->values()->filter(fn (EventAgendaSession $session) => $session->wasStarted())->keys()->last();
            $held = $room->reject(fn (EventAgendaSession $session) => $session->pressed() === EventAgendaSession::STATUS_CANCELLED);
            foreach ($room->values() as $i => $session) {
                $end = $session->ends_at
                    ?? $held->first(fn (EventAgendaSession $next) => $next->starts_at->gt($session->starts_at))?->starts_at
                    ?? $closes[$session->day_id] ?? null;
                $end = $end?->gt($session->starts_at) ? $end : null;
                // The room went on to a later one: one whose time has passed is over, as by the clock.
                $passed = $i < $started && ($end ?? $session->starts_at)->isPast();
                $session->expect($end, $started !== null && ! $passed);
            }
        }

        return $sessions;
    }

    /** @return array{0: ?Carbon, 1: bool} the same for one session: its expected end, and whether its room is run by hand */
    public function expectationOf(EventAgendaSession $session): array
    {
        $found = $session->event ? $this->agenda($session->event)->firstWhere('id', $session->id) : null;

        return $found ? [$found->expectedEnd(), $found->runByHand()] : [$session->ends_at, false];
    }

    /** The Agenda step's rows: the first sessions, in time order. */
    public function agendaRows(Event $event): array
    {
        return $this->stepSessions($event)->map(fn (EventAgendaSession $session) => [
            'uid' => $session->uid,
            'title' => $session->title,
            'starts_at' => LocalTime::toInput($session->starts_at),
            'ends_at' => LocalTime::toInput($session->ends_at),
            'room' => $session->room?->name,
            'speakers' => implode(', ', $session->speakerNames()),
            'is_fixed' => $session->is_fixed,
        ])->values()->all();
    }

    /** @return Collection<string, EventAgendaSession> by uid; the ones after these are never touched by the step */
    private function stepSessions(Event $event): Collection
    {
        return $event->agendaSessions()->with(['room', 'metas'])->limit(self::MAX_ROWS)->get()->keyBy('uid');
    }

    /** A short code of the whole agenda: another one means that someone changed it meanwhile. */
    public function agendaToken(?Event $event): string
    {
        return $event ? AgendaRun::token($event->agendaSessions()->with('metas')->get(), ['title', 'speakers', 'room_id']) : '';
    }

    /**
     * Nobody else changes the agenda until this transaction is over, and nobody did since the form with
     * this token was opened. The transaction's first query, so that everything after it reads the latest.
     * The event first, then its days: registering takes them in that order too.
     *
     * @throws ValidationException
     */
    public function holdAgenda(Event $event, ?string $token, string $refusal = self::CHANGED): void
    {
        Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
        EventDay::query()->where('event_id', $event->id)->lockForUpdate()->get();
        if ($token !== $this->agendaToken($event)) {
            throw ValidationException::withMessages(['agenda' => $refusal]);
        }
    }

    /**
     * What is wrong with the Agenda step, before anything of the event is saved.
     *
     * @param  ?list<array<string, mixed>>  $rows  as typed; null: the form has no agenda
     * @param  Carbon  $starts  the event's dates as typed, in UTC
     * @param  ?Event  $event  as it is before the save; null: a new one
     * @param  ?string  $token  agendaToken() when the form was opened
     * @return array<string, string> the form's field => what is wrong
     */
    public function agendaProblems(?array $rows, Carbon $starts, ?Carbon $ends, ?Event $event = null, ?string $token = null): array
    {
        $problems = [];
        $days = $event ? $this->daysMoved($event, $starts, $ends) : 0;
        if ($days !== 0 && $event->agendaSessions()->get()->contains(fn (EventAgendaSession $session) => $session->wasStarted())) {
            $problems['starts_at'] = self::STARTED;
        }
        if ($rows === null) {
            return $problems;
        }
        if ($event && $token !== $this->agendaToken($event)) {
            return ['agenda' => self::CHANGED];
        }
        if (count($rows) > self::MAX_ROWS) {
            return ['agenda' => 'At most '.self::MAX_ROWS.' items here. Add more on Days and sessions.'];
        }

        $typed = (new Event)->forceFill(['starts_at' => $starts, 'ends_at' => $ends, 'times_utc' => true]);
        $dates = $this->dates($typed);
        $sessions = $event ? $this->stepSessions($event) : collect();
        foreach (array_values($rows) as $i => $row) {
            $session = $sessions[$row['uid'] ?? ''] ?? null;
            [$from, $to] = $this->rowTimes($row, $session?->starts_at, $session?->ends_at, $days, $dates);
            // Its start wasn't touched: it stays on its day, also past midnight or on a day the event doesn't have any more.
            $kept = $session && $this->sameTime($from, $this->movedBy($session->starts_at, $days));
            $keptEnd = $session && $this->sameTime($to, $this->movedBy($session->ends_at, $days));
            if ($kept && $keptEnd) {
                continue;
            }
            $onADay = $kept || ($from && in_array($this->dateOf($from), $dates, true));
            $problems += array_filter([
                "agenda.{$i}.starts_at" => match (true) {
                    ! $from => 'When does it start?',
                    ! $onADay => 'Choose a time on one of the event\'s days ('.$this->rangeLabel($typed).').',
                    default => $kept ? null : $this->startsOutside($typed, $from),
                },
                "agenda.{$i}.ends_at" => match (true) {
                    // One that never had an end may stay without.
                    ! $to => $session && ! $session->ends_at ? null : 'When does it end?',
                    $from && $to->lte($from) => 'It must end after it starts.',
                    default => $keptEnd || ! $onADay ? null : $this->endsOutside($typed, $to),
                },
            ]);
        }
        $gone = $sessions->diffKeys(array_flip(array_filter(array_column($rows, 'uid'))))->map(fn (EventAgendaSession $session) => $this->mayDelete($session))->filter()->unique();
        if ($gone->isNotEmpty()) {
            $problems['agenda'] = $gone->implode(' ');
        }

        return $problems;
    }

    /**
     * Save the Agenda step (checked by agendaProblems()), once the event and its days are saved. A
     * session that is there keeps its seats, description, limit and link; one gone from the form
     * is deleted. A room that isn't there yet is made.
     *
     * @param  ?Event  $old  the event before the save, when it was there
     *
     * @throws ValidationException
     */
    public function saveAgenda(Event $event, array $rows, int $by, ?Event $old = null): void
    {
        $days = $old ? $this->daysMoved($old, $event->starts_at, $event->ends_at) : 0;

        Author::during($by, now(), fn () => DB::transaction(function () use ($event, $rows, $days) {
            EventDay::query()->where('event_id', $event->id)->lockForUpdate()->get();
            $sessions = $this->stepSessions($event);
            $dates = $this->dates($event);
            $rooms = $this->roomIds($event, array_column($rows, 'room'));
            $changes = [];

            foreach ($rows as $row) {
                $session = $sessions[$row['uid'] ?? ''] ?? null;
                [$from, $to] = $this->rowTimes($row, $this->movedBy($session?->starts_at, -$days), $this->movedBy($session?->ends_at, -$days), $days, $dates);
                $values = [
                    'title' => trim((string) $row['title']),
                    'speakers' => $this->names($row['speakers'] ?? null),
                    'room_id' => $rooms[$this->roomKey($row['room'] ?? null)] ?? null,
                    'is_fixed' => (bool) ($row['is_fixed'] ?? false),
                ];
                // One whose start stays keeps its day, also past midnight.
                $day = $session?->day_id && $this->sameTime($session->starts_at, $from) ? $session->day_id : $this->dayAt($event, $from)?->id;
                $times = ['day_id' => $day, 'starts_at' => $from, 'ends_at' => $to];
                if (! $session) {
                    $changes[] = $values + $times + ['status' => EventAgendaSession::STATUS_PLANNED];

                    continue;
                }
                if ($this->roomKey($session->room?->name) === $this->roomKey($row['room'] ?? null)) {
                    // The room it has, also when two have that name.
                    unset($values['room_id']);
                }
                $changed = array_filter($values, fn ($value, string $field) => $value !== $session->getAttribute($field), ARRAY_FILTER_USE_BOTH);
                if (! $this->sameTime($session->starts_at, $from) || ! $this->sameTime($session->ends_at, $to)) {
                    // A new plan: no "was 11:30" any more.
                    $plan = array_intersect_key($session->metaValues(), [EventAgendaSession::META_PLANNED_STARTS_AT => 1, EventAgendaSession::META_PLANNED_ENDS_AT => 1]);
                    $changed += $times + ($plan ? ['meta' => array_map(fn () => null, $plan)] : []);
                }
                if ($changed) {
                    $changes[] = ['uid' => $session->uid] + $changed;
                }
            }
            foreach ($sessions->diffKeys(array_flip(array_filter(array_column($rows, 'uid')))) as $session) {
                if ($reason = $this->mayDelete($session)) {
                    throw ValidationException::withMessages(['agenda' => $reason]);
                }
                $changes[] = ['uid' => $session->uid, 'remove' => true];
            }

            if ($changes) {
                app(BusinessEntityRecords::class)->save(AgendaRun::AGENDA, $event->uid, ['sessions' => $changes]);
                static::logInfo('Agenda saved', ['event' => $event->uid, 'sessions' => count($changes), 'by' => Author::current()]);
            }
        }));
    }

    /**
     * The rooms typed in the step, by roomKey(): the event's own, whatever the capitals; the others are made.
     *
     * @return array<string, int>
     */
    private function roomIds(Event $event, array $names): array
    {
        // Two of one name: the first.
        $known = fn () => $event->rooms()->get()->reverse()->mapWithKeys(fn (EventRoom $room) => [$this->roomKey($room->name) => (int) $room->id])->all();
        $rooms = $known();
        $new = [];
        foreach ($names as $name) {
            $key = $this->roomKey($name);
            if ($key !== '' && ! isset($rooms[$key])) {
                $new[$key] ??= trim((string) $name);
            }
        }
        if ($new === []) {
            return $rooms;
        }
        $sort = (int) $event->rooms()->max('sort');
        app(BusinessEntityRecords::class)->save(AgendaRun::AGENDA, $event->uid, [
            'rooms' => array_map(function (string $name) use (&$sort) {
                return ['name' => $name, 'sort' => ++$sort];
            }, array_values($new)),
        ]);

        return $known();
    }

    private function roomKey(?string $name): string
    {
        return mb_strtolower(trim((string) $name));
    }

    /**
     * A row's times in UTC. When the event itself moves, a time nobody touched goes with it, and so
     * does one that is on none of the event's new days.
     *
     * @param  ?Carbon  $start  the session's saved times, before the event moved
     * @param  list<string>  $dates  the event's dates now
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function rowTimes(array $row, ?Carbon $start, ?Carbon $end, int $days, array $dates): array
    {
        $from = LocalTime::fromInput($row['starts_at'] ?? null);
        $to = LocalTime::fromInput($row['ends_at'] ?? null);
        $untouched = $start && $this->sameTime($from, $start) && $this->sameTime($to, $end);

        return $from && ($untouched || ! in_array($this->dateOf($from), $dates, true))
            ? [$this->movedBy($from, $days), $this->movedBy($to, $days)]
            : [$from, $to];
    }

    /** A moment's calendar date in the event's own zone. */
    private function dateOf(Carbon $moment): string
    {
        return $moment->copy()->setTimezone(LocalTime::typedZone())->toDateString();
    }

    /** The same time of day in the event's own zone, this many days later (earlier: below 0). */
    private function movedBy(?Carbon $time, int $days): ?Carbon
    {
        return $time && $days !== 0 ? $time->copy()->setTimezone(LocalTime::typedZone())->addDays($days)->utc() : $time?->copy();
    }

    /** By how many days the whole event moves: its first and its last date by the same number, else 0. */
    private function daysMoved(Event $old, Carbon $starts, ?Carbon $ends): int
    {
        $edges = fn (Event $event) => array_map(
            fn (?\DateTimeInterface $time) => Carbon::parse($this->inEventZone($event, $time)->toDateString(), 'UTC'),
            [$event->starts_at, $event->ends_at ?? $event->starts_at],
        );
        [$first, $last] = $edges($old);
        [$newFirst, $newLast] = $edges((new Event)->forceFill(['starts_at' => $starts, 'ends_at' => $ends, 'times_utc' => true]));
        $days = (int) $first->diffInDays($newFirst);

        return $days === (int) $last->diffInDays($newLast) ? $days : 0;
    }

    /**
     * The event moved to another date: its days (the same rows, so what people chose and check-ins
     * stay attached) and its sessions move by as many days. Before syncDays().
     *
     * @throws ValidationException once a session was started
     */
    public function moveWith(Event $event, Event $old): void
    {
        $days = $this->isOn($event) ? $this->daysMoved($old, $event->starts_at, $event->ends_at) : 0;
        if ($days === 0) {
            return;
        }
        DB::transaction(function () use ($event, $days) {
            // The far end first: no two days on one date meanwhile.
            $rows = EventDay::query()->where('event_id', $event->id)->lockForUpdate()->get()->sortBy('date', descending: $days > 0);
            $sessions = $event->agendaSessions()->with('metas')->get();
            if ($sessions->contains(fn (EventAgendaSession $session) => $session->wasStarted())) {
                throw ValidationException::withMessages(['starts_at' => self::STARTED]);
            }
            foreach ($rows as $day) {
                $day->update([
                    'date' => $day->date->copy()->addDays($days),
                    'starts_at' => $this->movedBy($day->starts_at, $days),
                    'ends_at' => $this->movedBy($day->ends_at, $days),
                ]);
            }
            foreach ($sessions as $session) {
                foreach ([EventAgendaSession::META_PLANNED_STARTS_AT, EventAgendaSession::META_PLANNED_ENDS_AT] as $key) {
                    if ($planned = $session->metaTime($key)) {
                        $session->setMeta($key, $this->movedBy($planned, $days)->format('Y-m-d H:i:s'));
                    }
                }
                $session->update([
                    'starts_at' => $this->movedBy($session->starts_at, $days),
                    'ends_at' => $this->movedBy($session->ends_at, $days),
                    'updated_by' => Author::current(),
                ]);
            }
        });
        static::logInfo('Days and sessions moved with the event', ['event' => $event->uid, 'days' => $days, 'by' => Author::current()]);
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
        $sessions = $this->agenda($event);
        if ($days->isEmpty() && $sessions->isEmpty()) {
            return null;
        }
        $active = $registration?->isActive() ? $registration : null;
        $mine = $active ? EventAgendaSessionReservation::query()->where('registration_id', $active->id)->pluck('seats', 'session_id') : collect();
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
                'sessions' => $sessions->where('day_id', $day->id)->values()->map(fn (EventAgendaSession $s) => $this->sessionCard($s, $mine, $holder, $active))->all(),
            ])->all(),
            // The registration form asks which days; the registrant may change theirs.
            'ask_days' => $this->asksDays($event),
            'may_change_days' => $active !== null && $this->asksDays($event) && ! $event->isPast(),
            // Reserving a seat needs a confirmed registration.
            'may_reserve' => $holder,
        ];
    }

    /** One session as the pages show it. */
    public function sessionCard(EventAgendaSession $session, Collection $mine, bool $holder, ?EventRegistration $registration): array
    {
        $reserved = (int) ($session->reserved_seats ?? $this->reservedSeats($session));
        $left = $session->isLimited() ? max(0, (int) $session->capacity - $reserved) : null;
        $status = $session->shownStatus();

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
            // Over or cancelled: for app versions that don't know "status".
            'over' => $session->isOver(),
            'status' => $status,
            // Its time before it was changed on the day; null: that didn't change.
            'planned_starts_at' => $this->iso($session->plannedStart()),
            'planned_ends_at' => $this->iso($session->plannedEnd()),
            // The viewer's seats there (0: none).
            'reserved' => (int) ($mine[$session->id] ?? 0),
            // The most they may reserve (themselves and their guests).
            'max_seats' => $registration ? $this->peopleOf($registration) : 1,
            'has_online' => $session->online_url !== null,
            // Join online: for confirmed ticket holders only, and not when it is cancelled.
            'online_url' => $holder && $status !== EventAgendaSession::STATUS_CANCELLED ? $session->online_url : null,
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
        $reservations = EventAgendaSessionReservation::query()->where('registration_id', $registration->id)->pluck('seats', 'session_id');
        if ($reservations->isEmpty()) {
            return [];
        }
        $holder = $registration->status === EventRegistration::STATUS_REGISTERED;

        return $this->agenda($event)->whereIn('id', $reservations->keys())->values()->loadMissing('day')
            ->map(fn (EventAgendaSession $s) => $this->sessionCard($s, $reservations, $holder, $registration) + ['day' => $s->day?->label])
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
    public function checkInSession(EventRegistration $registration, EventAgendaSession $session): string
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
    public function undoSession(EventRegistration $registration, EventAgendaSession $session): bool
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
    public function doorCountsForSession(EventAgendaSession $session): array
    {
        return [
            'checked_in' => (int) $session->reservations()->whereNotNull('checked_in_at')->sum('seats'),
            'expected' => $this->reservedSeats($session),
        ];
    }

    /**
     * The counts of the place the door is set to; null: the event as a whole (people of confirmed
     * registrations, guests included).
     *
     * @return array{checked_in: int, expected: int}
     */
    public function doorCounts(Event $event, EventDay|EventAgendaSession|null $place = null): array
    {
        if ($place instanceof EventAgendaSession) {
            return $this->doorCountsForSession($place);
        }
        if ($place instanceof EventDay) {
            return $this->doorCountsForDay($event, $place);
        }
        $confirmed = $event->registrations()->where('status', EventRegistration::STATUS_REGISTERED);

        return [
            'checked_in' => (int) (clone $confirmed)->whereNotNull('checked_in_at')->sum(DB::raw('1 + guests')),
            'expected' => (int) (clone $confirmed)->sum(DB::raw('1 + guests')),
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
        $event->agendaSessions()->with('room')->whereNotNull('capacity')->get()
            ->reject(fn (EventAgendaSession $session) => $session->pressed() === EventAgendaSession::STATUS_CANCELLED)
            ->each(function (EventAgendaSession $session) use (&$places) {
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
    public function doorPlace(Event $event, ?string $place): EventDay|EventAgendaSession|null
    {
        [$kind, $uid] = array_pad(explode(':', (string) $place, 2), 2, '');

        return match ($kind) {
            'day' => $event->days()->where('uid', $uid)->first(),
            'session' => $event->agendaSessions()->whereNotNull('capacity')->where('uid', $uid)->first(),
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
            'sessions_label' => (string) $day->agendaSessions()->count(),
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
            'sessions_label' => (string) $room->agendaSessions()->count(),
        ];
    }

    /** A session as its form gets it: with the agenda as it is now, for the form's agenda_token. */
    public function openedSession(Event $event, EventAgendaSession $session): array
    {
        return $this->sessionRow($session) + ['agenda_token' => $this->agendaToken($event)];
    }

    public function sessionRow(EventAgendaSession $session): array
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
            'status_label' => MasterList::label(EventAgendaSession::STATUS_LIST, $session->shownStatus()),
            // The form's values.
            'starts_at' => LocalTime::toInput($session->starts_at),
            'ends_at' => LocalTime::toInput($session->ends_at),
            'room' => $session->room?->uid,
            'speakers' => $session->speakers,
            'description' => $session->description,
            'capacity' => $session->capacity,
            'online_url' => $session->online_url,
            'is_fixed' => $session->is_fixed,
        ];
    }
}
