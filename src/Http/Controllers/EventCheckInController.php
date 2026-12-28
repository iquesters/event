<?php

namespace Iquesters\Event\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Check-in at the entrance, for the organisers (website only; the app is for attendees).
 * The page opens the phone's camera and reads the pass's QR (the registration's code, as
 * the app and the website show it), or takes the code typed in. A confirmed registration
 * is checked in once; scanning it again says when it was. Undo puts it back.
 *
 * With days and sessions (the Schedule pack) the door says where it checks in: a day's
 * entrance (once per day; someone who didn't choose that day is let in with a note) or a
 * limited session's own door (only those with seats there). The counts are that place's.
 */
class EventCheckInController extends Controller
{
    use Loggable;

    public function show(Request $request, string $uid): View
    {
        $event = $this->find($request, $uid);
        $schedule = app(EventSchedule::class);
        $places = $schedule->isOn($event) ? $schedule->doorPlaces($event) : [];
        $at = (string) $request->query('at', '');
        if ($places !== [] && ! isset($places[$at])) {
            $at = (string) $schedule->defaultDoorPlace($event);
        }

        return view('event::manage.check-in', [
            'event' => $event,
            'places' => $places,
            'at' => $places === [] ? '' : $at,
            'counts' => $this->counts($event, $this->place($event, $at) ?: null),
        ]);
    }

    public function checkIn(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $place = $this->place($event, (string) $request->input('at'));
        if ($place === false) {
            return $this->answer($event, 'stale_place', null, 422);
        }
        $registration = $this->registration($event, (string) $request->input('code'));
        if (! $registration instanceof EventRegistration) {
            return $this->answer($event, $registration, null, 422, $place);
        }
        if ($registration->status !== EventRegistration::STATUS_REGISTERED) {
            return $this->answer($event, 'not_confirmed', $registration, 422, $place);
        }
        $schedule = app(EventSchedule::class);

        if ($place instanceof EventAgendaSession) {
            $result = $schedule->checkInSession($registration, $place);
            if ($result === 'checked_in') {
                $this->recorded('checked_in', $request, $event, $registration, $place);
            }

            return $this->answer($event, $result, $registration, $result === 'no_seat' ? 422 : 200, $place);
        }
        if ($place instanceof EventDay) {
            $result = $schedule->checkInDay($registration, $place, $request->user()?->id) ? 'checked_in' : 'already';
            if ($result === 'checked_in') {
                $this->recorded('checked_in', $request, $event, $registration, $place);
            }

            return $this->answer($event, $result, $registration, 200, $place);
        }

        if ($registration->checked_in_at) {
            return $this->answer($event, 'already', $registration);
        }
        $registration->forceFill(['checked_in_at' => now()])->save();
        $this->recorded('checked_in', $request, $event, $registration);

        return $this->answer($event, 'checked_in', $registration);
    }

    public function undo(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $place = $this->place($event, (string) $request->input('at'));
        if ($place === false) {
            return $this->answer($event, 'stale_place', null, 422);
        }
        $registration = $this->registration($event, (string) $request->input('code'));
        if (! $registration instanceof EventRegistration) {
            return $this->answer($event, $registration, null, 422, $place);
        }
        $schedule = app(EventSchedule::class);
        // Whether there was a check-in to undo (else nothing happened: no entry).
        $was = $registration->checked_in_at !== null;
        $undone = match (true) {
            $place instanceof EventAgendaSession => $schedule->undoSession($registration, $place),
            $place instanceof EventDay => $schedule->undoDay($registration, $place),
            default => $registration->forceFill(['checked_in_at' => null])->save() && $was,
        };
        if ($undone) {
            $this->recorded('check_in_undone', $request, $event, $registration, $place);
        }

        return $this->answer($event, 'undone', $registration, 200, $place);
    }

    /** One entry in the activity log and one line in the log, for each check-in or undo. */
    private function recorded(string $what, Request $request, Event $event, EventRegistration $registration, EventDay|EventAgendaSession|null $place = null): void
    {
        $at = match (true) {
            $place instanceof EventAgendaSession => ['session' => $place->uid],
            $place instanceof EventDay => ['day' => $place->uid],
            default => [],
        };
        ActivityLog::record("event.{$what}", $registration, ['event' => $event->uid, 'people' => 1 + (int) $registration->guests] + $at, (int) $event->organisation_id);
        static::logInfo($what === 'checked_in' ? 'Checked in' : 'Check-in undone', ['event' => $event->uid, 'registration' => $registration->uid, 'by' => $request->user()?->id] + $at);
    }

    /**
     * Where the door checks in ("day:{uid}" or "session:{uid}"); null: the event as a whole.
     * False: a place this door was set to that is gone now (deleted, its limit removed):
     * never quietly a whole-event check-in.
     */
    private function place(Event $event, string $at): EventDay|EventAgendaSession|null|false
    {
        $schedule = app(EventSchedule::class);
        if ($at === '' || ! $schedule->isOn($event)) {
            return null;
        }

        return $schedule->doorPlace($event, $at) ?? false;
    }

    /** When the registration was checked in at the place. */
    private function checkedInAt(EventRegistration $registration, EventDay|EventAgendaSession|null $place): mixed
    {
        return match (true) {
            $place instanceof EventAgendaSession => $place->reservations()->where('registration_id', $registration->id)->value('checked_in_at'),
            $place instanceof EventDay => app(EventSchedule::class)->checkedInOn($registration, $place),
            default => $registration->checked_in_at,
        };
    }

    /** The registration a pass code belongs to, or why not: not_found | other_event. */
    private function registration(Event $event, string $code): EventRegistration|string
    {
        // The QR holds the code; a link to it (or spaces) is accepted too: its last part. A pass
        // from before the move to UUIDs (an old ULID, e.g. one saved on a phone) still works.
        $code = Uid::normalize(trim(basename(trim($code))));
        if (! Uid::isUuid($code)) {
            return 'not_found';
        }
        $registration = EventRegistration::query()->where('uid', $code)->first();
        if (! $registration) {
            return 'not_found';
        }

        return (int) $registration->event_id === (int) $event->id ? $registration->setRelation('event', $event) : 'other_event';
    }

    private function answer(Event $event, string $result, ?EventRegistration $registration, int $status = 200, EventDay|EventAgendaSession|null $place = null): JsonResponse
    {
        $where = match (true) {
            $place instanceof EventAgendaSession => ' at '.$place->title,
            $place instanceof EventDay => ' on '.$place->label,
            default => '',
        };
        $at = $registration ? $this->checkedInAt($registration, $place) : null;
        $message = match ($result) {
            'checked_in' => 'Checked in'.$where.': '.$registration?->displayName().'.',
            'already' => 'Already checked in'.$where.' at '.LocalTime::at($at ? Carbon::parse($at) : null)?->format(LocalTime::clock() === '24' ? 'H:i' : 'g:i A').'.',
            'undone' => 'Check-in'.$where.' undone for '.$registration?->displayName().'.',
            'no_seat' => $registration?->displayName().' has no seat at '.($place instanceof EventAgendaSession ? $place->title : 'this session').'.',
            'not_confirmed' => match ($registration?->status) {
                EventRegistration::STATUS_AWAITING_PAYMENT => 'Not paid yet: '.$registration->displayName().' still has to pay.',
                EventRegistration::STATUS_UNDER_REVIEW => 'Payment still being checked for '.$registration->displayName().'.',
                default => 'This registration is cancelled.',
            },
            'other_event' => 'This pass is for another event.',
            'stale_place' => 'This door\'s place has changed or gone: reload the page and choose where you check people in.',
            default => 'No pass with this code.',
        };

        return response()->json([
            'success' => $status === 200,
            'result' => $result,
            'message' => $message,
            'registration' => $registration ? [
                'uid' => $registration->uid,
                'name' => $registration->displayName(),
                'people' => 1 + (int) $registration->guests,
                // Everyone on the pass (a paid registration lists them; a free one counts guests).
                'names' => array_values(array_filter(array_map(fn ($p) => $p['name'] ?? null, $registration->peopleList()))),
                'status_label' => $registration->statusLabel(),
                // Venue and seating: where they sit, and their entrance ("Stalls A12 (Gate 2)").
                'seats' => app(EventSeating::class)->labels($registration),
                'checked_in_at' => $at ? Carbon::parse($at)->utc()->format('Y-m-d\TH:i:s\Z') : null,
            ] : null,
            // A word for the door: a day they didn't choose, or how many seats they hold at a session.
            'note' => $registration ? $this->note($registration, $result, $place) : null,
            'counts' => $this->counts($event, $place),
        ], $status);
    }

    private function note(EventRegistration $registration, string $result, EventDay|EventAgendaSession|null $place): ?string
    {
        if (! in_array($result, ['checked_in', 'already'], true)) {
            return null;
        }
        if ($place instanceof EventDay && ! app(EventSchedule::class)->comesOn($registration, $place)) {
            $chosen = app(EventSchedule::class)->chosenLabels($registration);

            return 'They did not choose '.$place->label.($chosen ? ' (they chose '.implode(', ', $chosen).')' : '').'.';
        }
        if ($place instanceof EventAgendaSession) {
            $seats = (int) $place->reservations()->where('registration_id', $registration->id)->value('seats');

            return $seats > 1 ? $seats.' seats at this session.' : null;
        }

        return null;
    }

    /** @return array{checked_in: int, expected: int} people, guests included, of confirmed registrations (at the place, if one) */
    private function counts(Event $event, EventDay|EventAgendaSession|null $place = null): array
    {
        if ($place instanceof EventAgendaSession) {
            return app(EventSchedule::class)->doorCountsForSession($place);
        }
        if ($place instanceof EventDay) {
            return app(EventSchedule::class)->doorCountsForDay($event, $place);
        }
        $confirmed = $event->registrations()->where('status', EventRegistration::STATUS_REGISTERED);

        return [
            'checked_in' => (int) (clone $confirmed)->whereNotNull('checked_in_at')->sum(DB::raw('1 + guests')),
            'expected' => (int) (clone $confirmed)->sum(DB::raw('1 + guests')),
        ];
    }

    /** Another organisation's event looks like a missing one. */
    private function find(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
