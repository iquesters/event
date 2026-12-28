<?php

namespace Iquesters\Event\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaChange;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\MasterList;

/** What the pages of a running agenda show: "Run the agenda" for the organiser, the screen for the hall. It only reads. */
class AgendaBoard
{
    /** Cache: the last press in each room that a queued job may still have to write (remember()). */
    private const WAITING = 'event-agenda-waiting:';

    public function __construct(private readonly EventSchedule $schedule) {}

    /**
     * The agenda now, for the organiser: one day's sessions by room, each room with its token and
     * the press that Undo takes back.
     *
     * @param  ?EventDay  $day  null: the one of day()
     * @param  list<string>  $warnings  of the press just saved
     * @return array<string, mixed>
     */
    public function run(Event $event, ?EventDay $day = null, array $warnings = []): array
    {
        $days = $event->days()->get();
        $agenda = $this->schedule->agenda($event);
        $day ??= $this->day($days, $agenda);
        $rooms = $this->rooms($agenda, $day);
        $undos = $this->undos($event, $days, $agenda);

        return [
            'now' => $this->iso(now()),
            'day' => $day ? ['uid' => $day->uid, 'label' => $day->label] : null,
            'days' => $days->map(fn (EventDay $d) => ['uid' => $d->uid, 'label' => $d->label])->all(),
            'rooms' => $rooms->map(fn (Collection $sessions) => [
                // No room: both null.
                'uid' => $sessions->first()->room?->uid,
                'name' => $sessions->first()->room?->name,
                'token' => AgendaRun::token($sessions),
                'undo' => $undos[self::place($sessions->first())] ?? null,
                'sessions' => $sessions->map(fn (EventAgendaSession $session) => $this->card($session, $sessions))->all(),
            ])->all(),
            'warnings' => $warnings,
        ];
    }

    private function card(EventAgendaSession $session, Collection $room): array
    {
        $end = $session->expectedEnd();
        $state = $session->state();

        return [
            'uid' => $session->uid,
            'title' => $session->title,
            'speakers' => $session->speakerNames(),
            'room' => $session->room?->uid,
            'state' => $state,
            // Minutes past its expected end; only the organiser sees this.
            'over_by' => $session->pressed() === EventAgendaSession::STATUS_LIVE && $state === EventAgendaSession::NOW && $end?->isPast()
                ? ((int) floor($end->diffInMinutes(now())) ?: null) : null,
            'starts_at' => $this->iso($session->starts_at),
            'ends_at' => $this->iso($session->ends_at),
            'planned_starts_at' => $this->iso($session->plannedStart()),
            'planned_ends_at' => $this->iso($session->plannedEnd()),
            'is_fixed' => $session->is_fixed,
            'reserved' => (int) $session->reserved_seats,
            'buttons' => AgendaRun::buttons($session, $room),
        ];
    }

    /**
     * The agenda screen, for everyone in the hall: never links, seats, attendees or how late it is.
     *
     * @return array<string, mixed>
     */
    public function screen(Event $event): array
    {
        $agenda = $this->schedule->agenda($event);
        $day = $this->day($event->days()->get(), $agenda);
        $rooms = $this->rooms($agenda, $day);

        return [
            'title' => $event->title,
            // The event's own zone, whoever opens it.
            'timezone' => LocalTime::typedZone(),
            'now' => $this->iso(now()),
            'day' => $day ? ['label' => $day->label, 'date' => $day->date->toDateString()] : null,
            'rooms' => $rooms->map(fn (Collection $sessions) => ['name' => $sessions->first()->room?->name] + $this->nowAndNext($sessions))->all(),
            'sessions' => $rooms->flatten(1)->sortBy([['starts_at', 'asc'], ['id', 'asc']])->values()->map(fn (EventAgendaSession $session) => $this->line($session) + [
                'planned_starts_at' => $this->iso($session->plannedStart()),
                'planned_ends_at' => $this->iso($session->plannedEnd()),
                'status' => $session->shownStatus(),
            ])->all(),
        ];
    }

    /** @return array{now: ?array, next: ?array} a room's session now, and the first one after it that hasn't started */
    private function nowAndNext(Collection $sessions): array
    {
        $states = $sessions->map(fn (EventAgendaSession $session) => $session->state());
        $now = $states->filter(fn (string $state) => $state === EventAgendaSession::NOW)->keys()->last();
        // What was skipped before a later one started isn't next any more.
        $reached = $states->filter(fn (string $state) => in_array($state, [EventAgendaSession::NOW, EventAgendaSession::OVER], true))->keys()->last() ?? -1;
        $next = $states->filter(fn (string $state, int $i) => $i > $reached && in_array($state, [EventAgendaSession::PLANNED, EventAgendaSession::SOON], true))->keys()->first();

        return [
            'now' => $now === null ? null : $this->line($sessions[$now]),
            'next' => $next === null ? null : $this->line($sessions[$next]) + ['soon' => $states[$next] === EventAgendaSession::SOON],
        ];
    }

    private function line(EventAgendaSession $session): array
    {
        return [
            'title' => $session->title,
            'speakers' => $session->speakerNames(),
            'room' => $session->room?->name,
            'starts_at' => $this->iso($session->starts_at),
            'ends_at' => $this->iso($session->ends_at),
        ];
    }

    /** @return Collection<int, Collection<int, EventAgendaSession>> a day's sessions by room, in the rooms' order, those without a room last */
    private function rooms(Collection $agenda, ?EventDay $day): Collection
    {
        if (! $day) {
            return collect();
        }

        return $agenda->where('day_id', $day->id)
            ->groupBy(fn (EventAgendaSession $session) => (string) $session->room_id)
            ->map(fn (Collection $sessions) => $sessions->values()->toBase())
            ->sortBy(fn (Collection $sessions) => ($room = $sessions->first()->room) ? [0, $room->sort, $room->id] : [1, 0, 0])
            ->values()->toBase();
    }

    /**
     * Today's day of the event, else the next one, else the last. After midnight still the evening's,
     * while one of its sessions is on or its time hasn't passed yet.
     */
    private function day(Collection $days, Collection $agenda): ?EventDay
    {
        $today = now()->setTimezone(LocalTime::typedZone())->toDateString();
        $open = $agenda->filter(fn (EventAgendaSession $session) => $session->state() === EventAgendaSession::NOW
            || (! $session->isOver() && ($session->expectedEnd() ?? $session->starts_at)->isFuture()))->pluck('day_id');

        return $days->last(fn (EventDay $day) => $day->date->toDateString() < $today && $open->contains($day->id))
            ?? $days->first(fn (EventDay $day) => $day->date->toDateString() >= $today) ?? $days->last();
    }

    /**
     * The press Undo takes back in each room: its last one. Where that press moved the room's only
     * session away, the room isn't shown any more; then it is offered where the session is now.
     *
     * @return array<string, array{uid: string, label: string}> place() => the press
     */
    private function undos(Event $event, Collection $days, Collection $agenda): array
    {
        $waiting = Cache::get(self::WAITING.$event->id, []);
        $written = EventAgendaChange::query()->whereIn('uid', array_column($waiting, 'uid'))->get()->pluck('status', 'uid');
        $takenBack = array_column(array_filter($waiting, fn (array $press) => $press['undone']), 'uid');

        $last = EventAgendaChange::query()->whereIn('day_id', $days->modelKeys())->whereNotNull('session_id')
            ->where('status', MasterList::id(EventAgendaChange::STATUS_LIST, EventAgendaChange::DONE))
            ->whereNotIn('uid', $takenBack)
            ->selectRaw('max(id)')->groupBy('day_id', 'room_id');
        $presses = EventAgendaChange::query()->whereIn('id', $last)->with(['agendaSession', 'sessions'])->get()->mapWithKeys(fn (EventAgendaChange $change) => [
            self::place($change) => ['uid' => $change->uid, 'session' => $change->session_id, 'label' => self::label((string) $change->agendaSession?->title, $change->action, $this->minutes($change))],
        ])->all();
        // Not in the history yet: the last one of its room all the same.
        $presses = array_filter($waiting, fn (array $press) => ! $press['undone'] && ! isset($written[$press['uid']])) + $presses;

        $sessions = $agenda->keyBy('id');
        $shown = $agenda->mapWithKeys(fn (EventAgendaSession $session) => [self::place($session) => true]);
        $undos = [];
        foreach ($presses as $place => $press) {
            if (! $session = $sessions[$press['session']] ?? null) {
                continue;
            }
            $place = isset($shown[$place]) ? $place : self::place($session);
            // Uids are in the order of time.
            if (! isset($undos[$place]) || $press['uid'] > $undos[$place]['uid']) {
                $undos[$place] = ['uid' => $press['uid'], 'label' => $press['label']];
            }
        }

        return $undos;
    }

    /** How many minutes a press gave or took, as on its button. */
    private function minutes(EventAgendaChange $change): ?int
    {
        $row = $change->sessions->firstWhere('session_id', $change->session_id);
        if (! $row?->before_ends_at || ! $row->after_ends_at) {
            return null;
        }
        $from = $row->after_ends_at->gt($row->before_ends_at) ? AgendaRun::endAt($row->before_ends_at, $row->before_status, $change->created_at) : $row->before_ends_at;

        return (int) round($from->diffInMinutes($row->after_ends_at));
    }

    /**
     * A press just saved, or taken back: its history is written a moment later. Until then nobody is
     * offered an older one, or the same one again. Called while the event's days are locked.
     *
     * @param  EventAgendaSession|EventAgendaChange  $of  whose room and day the press was made in
     * @param  array{uid: string, session: ?int, label: string, undone: bool}  $press
     */
    public static function remember(Event $event, EventAgendaSession|EventAgendaChange $of, array $press): void
    {
        Cache::put(self::WAITING.$event->id, [self::place($of) => $press] + Cache::get(self::WAITING.$event->id, []), now()->addDay());
    }

    /** Is the history of a press of this event still to be written? It names sessions and rooms, so until then none may be deleted. */
    public static function isWriting(Event $event): bool
    {
        $days = $event->days()->pluck('id')->all();
        $waiting = array_filter(Cache::get(self::WAITING.$event->id, []), fn (string $place) => in_array((int) strtok($place, '|'), $days, true), ARRAY_FILTER_USE_KEY);
        $written = $waiting ? EventAgendaChange::query()->whereIn('uid', array_column($waiting, 'uid'))->get()->pluck('status', 'uid') : collect();

        return collect($waiting)->contains(fn (array $press) => $press['undone'] ? ($written[$press['uid']] ?? null) === EventAgendaChange::DONE : ! isset($written[$press['uid']]));
    }

    /** A room on a day (no room: its own place). */
    private static function place(EventAgendaSession|EventAgendaChange $of): string
    {
        return $of->day_id.'|'.$of->room_id;
    }

    /** What a press did, for its Undo button: "Talk +10 min", "Talk: Started". */
    public static function label(string $title, string $action, ?int $minutes): string
    {
        return $action === 'time' && $minutes
            ? $title.' '.($minutes > 0 ? '+' : '−').abs($minutes).' min'
            : $title.': '.MasterList::label(EventAgendaChange::ACTION_LIST, $action);
    }

    private function iso(?\DateTimeInterface $time): ?string
    {
        return $time ? Carbon::parse($time)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
