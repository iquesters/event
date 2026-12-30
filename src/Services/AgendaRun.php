<?php

namespace Iquesters\Event\Services;

use Carbon\Carbon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaChange;
use Iquesters\Event\Models\EventAgendaChangeSession;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Support\AgendaTimes;
use Iquesters\Event\Support\AgendaTimesResult;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Foundation\Services\Records\OfOrganisation;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Running an event's agenda on the day: the rules of the business entity event-agenda. An
 * organiser presses a button for one session,
 *
 *     PUT /api/foundation/v1/business-entity/update/event-agenda/{event}
 *     { "session": "…", "action": "time", "minutes": 10, "later": "move", "token": "…" }
 *
 * and this works out what changes, the later sessions in its room too (AgendaTimes); foundation
 * saves it. The answer is the agenda now (AgendaBoard::run()). What a page sends as values is
 * never saved as it is.
 *
 * Refused with 409: "changed" (someone else pressed meanwhile, with the agenda now), "choose" (move
 * the later sessions or keep them, with both results) and "wait" (Undo of a press whose history
 * isn't written yet). That history, event-agenda-change, is written by a queued job.
 */
class AgendaRun implements OfOrganisation, RecordRules
{
    use Loggable;

    /** The business entities (database/business-entities). */
    public const AGENDA = 'event-agenda';

    public const CHANGE = 'event-agenda-change';

    public const UNDO = 'undo';

    /** While the history of a press is still being written. */
    public const WAIT = 'One moment, this is still being saved.';

    /** The most minutes one press adds or takes away. */
    private const MOST_MINUTES = 15;

    private ?Event $event = null;

    private string $action = '';

    /** The session whose button was pressed (Undo: of the press taken back), as it was. */
    private ?EventAgendaSession $session = null;

    /** The day the answer shows: the session's, before the press (Undo: where it is again). */
    private ?EventDay $day = null;

    private ?string $later = null;

    private ?int $minutes = null;

    /** @var array<int, EventAgendaSession> id => as it was */
    private array $before = [];

    /** @var array<int, array<string, mixed>> id => its new values, metas under "meta" */
    private array $changes = [];

    /** @var list<string> */
    private array $warnings = [];

    /** The press Undo takes back. */
    private ?EventAgendaChange $undone = null;

    public function __construct(private readonly EventSchedule $schedule, private readonly AgendaBoard $board) {}

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        $this->event = $action === 'update' ? Event::query()->where('uid', (string) $uid)->first() : null;

        return $this->event && $this->schedule->isOn($this->event) && EventAccess::may($user, $this->event, EventCrew::AGENDA);
    }

    /** The crew with the agenda duty is in no organisation. */
    public function organisationId(): ?int
    {
        return $this->event?->organisation_id;
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $input = Validator::validate($input, [
            'action' => ['required', Rule::in([...array_keys(EventAgendaChange::ACTIONS), self::UNDO])],
            'session' => ['required_unless:action,'.self::UNDO, 'nullable', 'string'],
            'uid' => ['required_if:action,'.self::UNDO, 'nullable', 'string'],
            'minutes' => ['required_if:action,time', 'nullable', 'integer', 'between:-'.self::MOST_MINUTES.','.self::MOST_MINUTES, 'not_in:0'],
            'later' => ['nullable', Rule::in([AgendaTimes::MOVE, AgendaTimes::KEEP])],
            'token' => ['nullable', 'string'],
            'starts_at' => ['nullable', 'string'],
            'ends_at' => ['nullable', 'string'],
            'room' => ['nullable', 'string'],
        ]);
        $this->action = $input['action'];
        $this->later = $input['later'] ?? null;

        // One press at a time, before anything is read.
        EventDay::query()->where('event_id', $this->event->id)->lockForUpdate()->get();

        if ($this->action === self::UNDO) {
            $this->undo($input['uid']);
        } else {
            $this->press($input);
        }

        return ['sessions' => array_map(fn (int $id) => ['uid' => $this->before[$id]->uid] + $this->changes[$id], array_keys($this->changes))];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        if ($this->changes === []) {
            return;
        }
        $history->say('event.agenda_changed', ['events', $this->event->uid], array_filter([
            'pressed' => $this->action,
            'session' => $this->session?->uid,
            'minutes' => $this->minutes,
            'later' => $this->later,
        ]), (int) $this->event->organisation_id);

        if ($this->action === self::UNDO) {
            $history->change(self::CHANGE, $this->undone->uid, ['change__status' => EventAgendaChange::UNDONE]);
            AgendaBoard::remember($this->event, $this->undone, ['uid' => $this->undone->uid, 'session' => $this->undone->session_id, 'label' => '', 'undone' => true]);

            return;
        }
        $press = $history->record(self::CHANGE, [
            'change__day_id' => $this->session->day_id,
            'change__room_id' => $this->session->room_id,
            'change__session_id' => $this->session->id,
            'change__action' => $this->action,
            'change__status' => EventAgendaChange::DONE,
            'meta' => $this->later ? ['change__'.EventAgendaChange::META_LATER => $this->later] : [],
            'sessions' => array_map($this->row(...), array_keys($this->changes)),
        ]);
        AgendaBoard::remember($this->event, $this->session, ['uid' => $press, 'session' => $this->session->id, 'label' => AgendaBoard::label($this->session->title, $this->action, $this->minutes), 'undone' => false]);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Agenda changed', ['event' => $this->event->uid, 'pressed' => $this->action, 'session' => $this->session?->uid, 'sessions' => count($this->changes), 'by' => auth()->id()]);
        if ($this->action === 'cancel') {
            Hook::fire('event.agenda_session.cancelled', $this->event, ['session' => $this->session->only(['uid', 'title', 'starts_at'])]);
        }

        return $this->board->run($this->event, $this->day, $this->warnings);
    }

    /**
     * What an organiser can do with a session now.
     *
     * @param  Collection<int, EventAgendaSession>  $room  the sessions of its room that day
     * @return list<string>
     */
    public static function buttons(EventAgendaSession $session, Collection $room): array
    {
        $time = $session->expectedEnd() ? ['time'] : [];

        return match ($session->pressed()) {
            EventAgendaSession::STATUS_PLANNED => ['start', ...$time, 'reschedule', 'cancel'],
            EventAgendaSession::STATUS_LIVE => ['end', ...(self::next($session, $room) ? ['start_next'] : []), ...$time, 'cancel'],
            EventAgendaSession::STATUS_CANCELLED => ['reschedule'],
            default => [],
        };
    }

    /**
     * A short code of some sessions as they are; another one means that someone changed them.
     *
     * @param  iterable<EventAgendaSession>  $sessions
     * @param  list<string>  $also  more columns that count
     */
    public static function token(iterable $sessions, array $also = []): string
    {
        $code = '';
        foreach ($sessions as $session) {
            $code .= json_encode([
                $session->id, $session->pressed(), $session->starts_at?->getTimestamp(), $session->ends_at?->getTimestamp(), $session->is_fixed,
                array_map(fn (string $key) => $session->metaTime($key)?->getTimestamp(), EventAgendaSession::METAS),
                $session->only($also),
            ]);
        }

        return substr(hash('sha256', $code), 0, 16);
    }

    private function press(array $input): void
    {
        $session = EventAgendaSession::query()->where('event_id', $this->event->id)->where('uid', $input['session'])->lockForUpdate()->first()
            ?? throw new \RuntimeException('Record not found');
        EventAgendaSession::query()->where('event_id', $this->event->id)->where('day_id', $session->day_id)->lockForUpdate()->get();
        $agenda = $this->schedule->agenda($this->event);
        $this->session = $session = $agenda->firstWhere('id', $session->id);
        $this->day = $session->day;
        $room = $agenda->filter(fn (EventAgendaSession $s) => $s->day_id === $session->day_id && $s->room_id === $session->room_id)->values();

        // Reschedule and Cancel are forms: they send no code when opened from the list of sessions.
        $token = $input['token'] ?? null;
        $mayMiss = in_array($this->action, ['reschedule', 'cancel'], true);
        if (($token !== self::token($room) && ! ($mayMiss && blank($token))) || ! in_array($this->action, self::buttons($session, $room), true)) {
            throw $this->changed('The agenda changed since.');
        }

        match ($this->action) {
            'start' => $this->start($session, $room),
            'end' => $this->end($session, $room, true),
            'start_next' => $this->startNext($session, $room),
            'time' => $this->time($session, $room, (int) $input['minutes']),
            'reschedule' => $this->reschedule($session, $agenda, $input),
            'cancel' => $this->set($session, ['status' => EventAgendaSession::STATUS_CANCELLED]),
        };
    }

    // ---- The buttons ----

    /** The one that is on in this room ends first. */
    private function start(EventAgendaSession $session, Collection $room): void
    {
        foreach ($room as $other) {
            if ($other->pressed() === EventAgendaSession::STATUS_LIVE) {
                $this->set($other, ['status' => EventAgendaSession::STATUS_ENDED, 'meta' => [EventAgendaSession::META_ENDED_AT => now()]]);
            }
        }
        $this->set($session, ['status' => EventAgendaSession::STATUS_LIVE, 'meta' => [EventAgendaSession::META_STARTED_AT => now()]]);
    }

    /** Ended early: the later ones move only if the organiser says so; $ask: when there are any. */
    private function end(EventAgendaSession $session, Collection $room, bool $ask = false): void
    {
        $end = $session->expectedEnd();
        $minutes = $end?->isFuture() ? (int) floor(now()->diffInMinutes($end)) : 0;
        $earlier = $minutes > 0 ? $this->times($session)->endedEarly($this->list($room), $session->uid, $minutes) : new AgendaTimesResult;
        if ($ask && $this->later === null && $earlier->times !== []) {
            throw new RecordRefused(self::forward($minutes), 'choose', [
                'minutes' => $minutes,
                'move' => $this->shown($earlier, $room, $session),
                'keep' => $this->shown(new AgendaTimesResult, $room, $session),
            ]);
        }
        $this->set($session, ['status' => EventAgendaSession::STATUS_ENDED, 'meta' => [EventAgendaSession::META_ENDED_AT => now()]]);
        if ($this->later === AgendaTimes::MOVE) {
            $this->apply($earlier, $room);
        }
    }

    private function startNext(EventAgendaSession $session, Collection $room): void
    {
        $this->end($session, $room);
        $this->set(self::next($session, $room), ['status' => EventAgendaSession::STATUS_LIVE, 'meta' => [EventAgendaSession::META_STARTED_AT => now()]]);
    }

    /** More or less time. More for one that is past its end: from now. */
    private function time(EventAgendaSession $session, Collection $room, int $minutes): void
    {
        $this->minutes = $minutes;
        $end = $minutes > 0 ? self::endAt($session->expectedEnd(), $session->pressed(), now()) : $session->expectedEnd();
        $result = $this->times($session)->change($this->list($room), $session->uid, $end->copy()->addMinutes($minutes), $this->later);
        if ($result->refused) {
            throw ValidationException::withMessages(['minutes' => $result->refused]);
        }
        if ($result->mustChoose()) {
            throw new RecordRefused($minutes > 0 ? 'Move the later sessions, or keep their times?' : self::forward(-$minutes), 'choose', [
                'move' => $this->shown($result->move, $room, $session),
                'keep' => $this->shown($result->keep, $room, $session),
            ]);
        }
        $this->apply($result, $room);
    }

    /** Another time, day or room; the others stay. A cancelled one is put back. */
    private function reschedule(EventAgendaSession $session, Collection $agenda, array $input): void
    {
        $starts = LocalTime::fromInput($input['starts_at'] ?? null);
        $ends = LocalTime::fromInput($input['ends_at'] ?? null);
        if (! $starts) {
            throw ValidationException::withMessages(['starts_at' => 'When does it start?']);
        }
        if ($ends && $ends->lte($starts)) {
            throw ValidationException::withMessages(['ends_at' => 'It must end after it starts.']);
        }
        // Past midnight it stays on its evening's day, unless its start is changed.
        $day = ($this->schedule->sameTime($session->starts_at, $starts) ? $session->day : null)
            ?? $this->schedule->dayAt($this->event, $starts)
            ?? throw ValidationException::withMessages(['starts_at' => 'Choose a time on one of the event\'s days ('.$this->schedule->rangeLabel($this->event).').']);
        $room = filled($input['room'] ?? null) ? $this->event->rooms()->where('uid', $input['room'])->first() : null;
        if (filled($input['room'] ?? null) && ! $room) {
            throw ValidationException::withMessages(['room' => 'Choose one of the event\'s rooms.']);
        }

        $changes = [];
        if ($session->pressed() === EventAgendaSession::STATUS_CANCELLED) {
            $changes = ['status' => EventAgendaSession::STATUS_PLANNED, 'meta' => [EventAgendaSession::META_STARTED_AT => null]];
        }
        $this->set($session, $changes + ['starts_at' => $starts, 'ends_at' => $ends, 'day_id' => $day->id, 'room_id' => $room?->id]);

        $ends ??= $starts;
        foreach ($agenda as $other) {
            if ($other->id !== $session->id && $other->day_id === $day->id && $other->room_id === $room?->id
                && in_array($other->pressed(), [EventAgendaSession::STATUS_PLANNED, EventAgendaSession::STATUS_LIVE], true)
                && $other->starts_at->lt($ends) && ($other->expectedEnd() ?? $other->starts_at)->gt($starts)) {
                $this->warnings[] = "{$session->title} overlaps {$other->title}.";
            }
        }
    }

    /** Take back a press: every session it changed gets its "before" again, if nobody changed it since. */
    private function undo(string $uid): void
    {
        $this->undone = $change = EventAgendaChange::query()->where('uid', $uid)->whereHas('day', fn ($query) => $query->where('event_id', $this->event->id))
            ->with(['sessions.metas', 'agendaSession', 'day'])->first();
        if (! $change) {
            throw new RecordRefused(self::WAIT, 'wait');
        }
        $this->session = $change->agendaSession;
        $this->day = $change->day;
        $sessions = EventAgendaSession::query()->whereIn('id', $change->sessions->pluck('session_id'))->lockForUpdate()->with('metas')->get()->keyBy('id');
        $rooms = EventRoom::query()->where('event_id', $this->event->id)->pluck('id')->all();

        foreach ($change->sessions as $row) {
            $session = $sessions[$row->session_id];
            $metas = $row->metas->pluck('meta_value', 'meta_key');
            $moved = $metas->has(EventAgendaChangeSession::META_AFTER_ROOM);
            if ($change->status !== EventAgendaChange::DONE
                || $session->pressed() !== $row->after_status
                || ! $session->starts_at->equalTo($row->after_starts_at)
                || $session->ends_at?->getTimestamp() !== $row->after_ends_at?->getTimestamp()
                || ($moved && $session->room_id !== self::id($metas[EventAgendaChangeSession::META_AFTER_ROOM]))) {
                throw $this->changed('The agenda changed since. Use the buttons to set it right.');
            }
            $room = self::id($metas[EventAgendaChangeSession::META_BEFORE_ROOM] ?? null);
            $values = [
                'status' => $row->before_status ?? EventAgendaSession::STATUS_PLANNED,
                'starts_at' => $row->before_starts_at,
                'ends_at' => $row->before_ends_at,
                // The day it was on, also past midnight: a press changes only sessions of its own day.
                'day_id' => $change->day_id,
                ...$moved ? ['room_id' => in_array($room, $rooms, true) ? $room : null] : [],
            ];
            foreach (EventAgendaSession::METAS as $key) {
                $values['meta'][$key] = $metas[EventAgendaChangeSession::BEFORE.$key] ?? null;
            }
            $this->set($session, $values, plan: false);
        }
    }

    // ---- What changes ----

    /**
     * Note a session's new values: only those that are different. The first time a press changes
     * its time, the time before goes into its metas ($plan).
     */
    private function set(EventAgendaSession $session, array $values, bool $plan = true): void
    {
        $metas = $values['meta'] ?? [];
        unset($values['meta']);
        $changed = array_filter($values, fn (mixed $value, string $field) => match ($field) {
            'status' => $value !== $session->pressed(),
            'starts_at', 'ends_at' => $value?->getTimestamp() !== $session->getAttribute($field)?->getTimestamp(),
            default => $value !== $session->getAttribute($field),
        }, ARRAY_FILTER_USE_BOTH);

        if ($plan && (array_key_exists('starts_at', $changed) || array_key_exists('ends_at', $changed)) && ! $session->metaTime(EventAgendaSession::META_PLANNED_STARTS_AT)) {
            $metas += [EventAgendaSession::META_PLANNED_STARTS_AT => $session->starts_at] + ($session->ends_at ? [EventAgendaSession::META_PLANNED_ENDS_AT => $session->ends_at] : []);
        }
        // One that isn't there needn't be taken away.
        $metas = array_filter($metas, fn (mixed $time, string $key) => $time !== null || $session->metaTime($key), ARRAY_FILTER_USE_BOTH);
        if ($changed === [] && $metas === []) {
            return;
        }

        $changed = array_map(fn (mixed $value) => $value instanceof \DateTimeInterface ? self::text($value) : $value, $changed);
        $metas = array_map(fn (mixed $time) => $time instanceof \DateTimeInterface ? self::text($time) : $time, $metas);
        $this->before[$session->id] = $session;
        $all = $this->changes[$session->id] ?? [];
        $this->changes[$session->id] = [...$all, ...$changed, 'meta' => [...$all['meta'] ?? [], ...$metas]];
    }

    /** The new times AgendaTimes worked out. */
    private function apply(AgendaTimesResult $result, Collection $room): void
    {
        foreach ($result->times as $uid => $times) {
            $this->set($room->firstWhere('uid', $uid), $times);
        }
        $this->warnings = [...$this->warnings, ...$result->warnings];
    }

    /** One session of the press in the history: before and after. */
    private function row(int $id): array
    {
        $before = $this->before[$id];
        $after = $this->changes[$id];
        $metas = array_key_exists('room_id', $after)
            ? [EventAgendaChangeSession::META_BEFORE_ROOM => $before->room_id, EventAgendaChangeSession::META_AFTER_ROOM => $after['room_id']] : [];
        foreach (EventAgendaSession::METAS as $key) {
            if ($time = $before->metaTime($key)) {
                $metas[EventAgendaChangeSession::BEFORE.$key] = self::text($time);
            }
        }
        $time = fn (string $field) => $before->getAttribute($field) ? self::text($before->getAttribute($field)) : null;

        return [
            'session_id' => $id,
            'before_status' => $before->status,
            'after_status' => $after['status'] ?? $before->pressed(),
            'before_starts_at' => $time('starts_at'),
            'after_starts_at' => $after['starts_at'] ?? $time('starts_at'),
            'before_ends_at' => $time('ends_at'),
            'after_ends_at' => array_key_exists('ends_at', $after) ? $after['ends_at'] : $time('ends_at'),
            'meta' => $metas,
        ];
    }

    // ---- Help ----

    private static function forward(int $minutes): string
    {
        return "Bring the later sessions forward by {$minutes} min?";
    }

    /** What more minutes are added to: when it ends, or for one that is on and past its end, now. */
    public static function endAt(Carbon $end, ?string $status, \DateTimeInterface $now): Carbon
    {
        $now = Carbon::instance($now)->startOfMinute();

        return $status === EventAgendaSession::STATUS_LIVE && $now->gt($end) ? $now : $end;
    }

    /** The first planned one after it in its room. */
    private static function next(EventAgendaSession $session, Collection $room): ?EventAgendaSession
    {
        return $room->slice($room->search(fn (EventAgendaSession $s) => $s->id === $session->id) + 1)
            ->first(fn (EventAgendaSession $s) => $s->pressed() === EventAgendaSession::STATUS_PLANNED);
    }

    private function times(EventAgendaSession $session): AgendaTimes
    {
        return new AgendaTimes($session->day ? $this->schedule->endsAt($session->day, $this->event) : null);
    }

    /** A room's sessions for AgendaTimes: without cancelled and ended ones. */
    private function list(Collection $room): array
    {
        return $room->filter(fn (EventAgendaSession $session) => in_array($session->pressed(), [EventAgendaSession::STATUS_PLANNED, EventAgendaSession::STATUS_LIVE], true))
            ->map(fn (EventAgendaSession $session) => [
                'uid' => $session->uid,
                'title' => $session->title,
                'starts_at' => $session->starts_at->copy(),
                'ends_at' => $session->expectedEnd()?->copy(),
                'is_fixed' => $session->is_fixed,
                'live' => $session->pressed() === EventAgendaSession::STATUS_LIVE,
            ])->values()->all();
    }

    /** One of the two choices: which other sessions change, from and to. */
    private function shown(AgendaTimesResult $result, Collection $room, EventAgendaSession $pressed): array
    {
        $range = fn (?\DateTimeInterface $start, ?\DateTimeInterface $end) => implode(' – ', array_filter([LocalTime::show($start, 'time'), LocalTime::show($end, 'time')]));
        $sessions = $room->filter(fn (EventAgendaSession $session) => $session->id !== $pressed->id && isset($result->times[$session->uid]));

        return [
            'sessions' => $sessions->map(fn (EventAgendaSession $session) => [
                'title' => $session->title,
                'from' => $range($session->starts_at, $session->expectedEnd()),
                'to' => $range(...array_values($result->times[$session->uid])),
            ])->values()->all(),
            'warnings' => $result->warnings,
            'refused' => $result->refused,
        ];
    }

    private function changed(string $message): RecordRefused
    {
        return new RecordRefused($message, 'changed', ['agenda' => $this->board->run($this->event, $this->day)]);
    }

    private static function id(mixed $value): ?int
    {
        return filled($value) ? (int) $value : null;
    }

    private static function text(\DateTimeInterface $time): string
    {
        return Carbon::instance($time)->utc()->format('Y-m-d H:i:s');
    }
}
