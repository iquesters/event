<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventDoor;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRefused;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * One person of a pass checked in, or that undone (only the event's admins): the business entity
 * event-check-in, the person's row and on the pass the time its first person came:
 *   PUT business-entity/update/event-check-in/{registration}  {person: 1, at: "day:{uid}"}
 *   PUT business-entity/update/event-check-in/{registration}  {person: 1, at: "day:{uid}", undo: true}
 */
class CheckInRules implements RecordRules
{
    use Loggable;

    /** The business entity (database/business-entities). */
    public const CHECK_IN = 'event-check-in';

    private ?EventRegistration $registration = null;

    private EventDay|EventAgendaSession|null $place = null;

    private int $person = 0;

    private bool $undo = false;

    public function __construct(private readonly EventDoor $door) {}

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        $this->registration = $action === 'update' ? EventRegistration::query()->with('event')->where('uid', (string) $uid)->first() : null;
        $event = $this->registration?->event;
        $this->undo = ! empty($input['undo']);

        // Undo isn't for crew.
        return $event && EventAccess::may($user, $event, EventCrew::CHECK_IN) && (! $this->undo || EventAccess::canManageEvent($user, $event));
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $event = $this->registration->event;
        // One save for a pass at a time, so that two doors, or a double slide, never check someone in twice.
        $this->registration = EventRegistration::query()->whereKey($this->registration->id)->lockForUpdate()->firstOrFail()->setRelation('event', $event);
        $place = $this->door->place($event, (string) ($input['at'] ?? ''));
        if ($place === false) {
            throw new RecordRefused(TicketCode::STALE_PLACE, 'stale_place');
        }
        $this->place = $place;
        $this->person = (int) Validator::validate($input, ['person' => ['required', 'integer', 'min:0', 'max:'.(int) $this->registration->guests]])['person'];
        $in = $this->door->checkIns($this->registration, $place);
        $theirs = $in->where('person', $this->person);

        return $this->undo ? $this->undone($theirs) : $this->checkedIn($in, $theirs->isNotEmpty());
    }

    private function checkedIn($in, bool $already): array
    {
        if ($why = TicketCode::notConfirmed($this->registration)) {
            throw new RecordRefused($why, 'not_confirmed');
        }
        // Another door was quicker: the page shows it as it is now.
        if ($already) {
            throw new RecordRefused($this->name().' is checked in already.', 'already', $this->pass());
        }
        $seats = $this->door->seats($this->registration, $this->place);
        if ($seats !== null && $in->unique('person')->count() >= $seats) {
            throw new RecordRefused($this->name().' has no seat at '.$this->place->title.'.', 'no_seat', $this->pass());
        }
        $now = now();

        return ['people' => [[
            'person' => $this->person,
            'day_id' => $this->place instanceof EventDay ? $this->place->id : null,
            'agenda_session_id' => $this->place instanceof EventAgendaSession ? $this->place->id : null,
            'status' => EventPersonCheckIn::CHECKED_IN,
            'checked_in_at' => $now,
            'checked_in_by' => (int) auth()->id(),
        ]]] + ($this->registration->checked_in_at || $this->place instanceof EventAgendaSession ? [] : ['pass__checked_in_at' => $now]);
    }

    private function undone($theirs): array
    {
        if ($theirs->isEmpty()) {
            throw new RecordRefused($this->name().' is not checked in.', 'not_in', $this->pass());
        }
        $save = ['people' => $theirs->map(fn (EventPersonCheckIn $row) => ['uid' => $row->uid, 'status' => EventPersonCheckIn::UNDONE])->values()->all()];
        if ($this->place instanceof EventAgendaSession) {
            return $save;
        }

        // The pass's own time: its first person still in, on any day.
        return $save + ['pass__checked_in_at' => EventPersonCheckIn::query()->in()->where('registration_id', $this->registration->id)
            ->whereNull('agenda_session_id')->whereKeyNot($theirs->modelKeys())->min('checked_in_at')];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $history->say($this->undo ? 'event.check_in_undone' : 'event.checked_in', ['event_registrations', (string) $this->registration->uid],
            ['event' => $this->registration->event->uid, 'people' => 1] + $this->at(), (int) $this->registration->event->organisation_id);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo($this->undo ? 'Check-in undone' : 'Checked in', ['event' => $this->registration->event->uid, 'registration' => $this->registration->uid, 'by' => auth()->id()] + $this->at());

        return new RecordAnswer($this->pass(), $this->undo ? 'Check-in undone for '.$this->name().'.' : $this->name().' is checked in.');
    }

    /** @return array<string, string> */
    private function at(): array
    {
        return match (true) {
            $this->place instanceof EventAgendaSession => ['session' => $this->place->uid],
            $this->place instanceof EventDay => ['day' => $this->place->uid],
            default => [],
        };
    }

    private function name(): string
    {
        return PassPeople::of($this->registration)[$this->person]['name'];
    }

    private function pass(): array
    {
        return $this->door->pass($this->registration, $this->place);
    }
}
