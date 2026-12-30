<?php

namespace Iquesters\Event\Services;

use Illuminate\Support\Collection;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\PassPeople;

/**
 * Who of a pass is in, at the place a door checks in: a day's entrance (each person once that
 * day), a limited session's own door (as many as the pass has seats there), or the event as a
 * whole. It only reads; Support\CheckInRules saves.
 */
class EventDoor
{
    public function __construct(private readonly EventSchedule $schedule) {}

    /**
     * Where the door checks in ("day:{uid}" or "session:{uid}"); null: the event as a whole.
     * False: a place this door was set to that is gone now (deleted, its limit removed):
     * never quietly a whole-event check-in.
     */
    public function place(Event $event, string $at): EventDay|EventAgendaSession|null|false
    {
        if ($at === '' || ! $this->schedule->isOn($event)) {
            return null;
        }

        return $this->schedule->doorPlace($event, $at) ?? false;
    }

    /** The check-ins at a place, the first ones first. @return Collection<int, EventPersonCheckIn> */
    public function checkIns(EventRegistration $registration, EventDay|EventAgendaSession|null $place): Collection
    {
        return EventPersonCheckIn::query()->in()->where('registration_id', $registration->id)
            ->where('agenda_session_id', $place instanceof EventAgendaSession ? $place->id : null)
            ->when($place instanceof EventDay, fn ($q) => $q->where('day_id', $place->id))
            ->orderBy('checked_in_at')->orderBy('id')->get();
    }

    /** How many of the pass may go in there; null: everyone. */
    public function seats(EventRegistration $registration, EventDay|EventAgendaSession|null $place): ?int
    {
        return $place instanceof EventAgendaSession ? (int) $place->reservations()->where('registration_id', $registration->id)->value('seats') : null;
    }

    /**
     * The pass as the page shows it: a row for each person, those still to come first.
     *
     * @return array<string, mixed>
     */
    public function pass(EventRegistration $registration, EventDay|EventAgendaSession|null $place): array
    {
        $in = $this->checkIns($registration, $place)->unique('person')->keyBy('person');
        $seats = $this->seats($registration, $place);
        $rows = [];
        foreach (PassPeople::of($registration) as $i => $person) {
            $rows[] = [
                // What the slide sends, and Undo.
                'send' => ['person' => $i],
                'name' => $person['name'],
                'detail' => $person['detail'],
                'meal' => null,
                'done' => isset($in[$i]) ? PassPeople::done('Checked in', $in[$i]->checked_in_at) : null,
                'none' => ! isset($in[$i]) && $seats !== null && $in->count() >= $seats ? 'No seat here' : null,
            ];
        }

        return [
            'uid' => $registration->uid,
            'title' => PassPeople::count($registration),
            'short_code' => $registration->shortCode(),
            'note' => $this->note($registration, $place, $seats),
            'people' => PassPeople::sorted($rows),
            'counts' => $this->schedule->doorCounts($registration->event, $place),
        ];
    }

    /** A word for the door: a day they didn't choose, or how many seats they have at a session. */
    private function note(EventRegistration $registration, EventDay|EventAgendaSession|null $place, ?int $seats): ?string
    {
        if ($place instanceof EventDay && ! $this->schedule->comesOn($registration, $place)) {
            $chosen = $this->schedule->chosenLabels($registration);

            return 'They did not choose '.$place->label.($chosen ? ' (they chose '.implode(', ', $chosen).')' : '').'.';
        }

        return $seats > 1 ? $seats.' seats at this session.' : null;
    }
}
