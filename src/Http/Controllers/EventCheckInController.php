<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventDoor;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\TicketCode;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Check-in at the entrance, for the organisers and the crew with that duty (website only; the
 * app is for attendees). The page opens the phone's camera and reads the pass's QR, or takes
 * the ticket's short code typed in (TicketCode), and shows everyone on the pass. Each person
 * is then checked in by themselves (CheckInRules); the event's admins can undo it.
 *
 * With days and sessions (the Schedule pack) the door says where it checks in: a day's
 * entrance (each person once per day; someone who didn't choose that day is let in with a note)
 * or a limited session's own door (only those with seats there). The counts are that place's.
 */
class EventCheckInController extends Controller
{
    public function __construct(private readonly EventDoor $door, private readonly EventSchedule $schedule) {}

    public function show(Request $request, string $uid): View
    {
        $event = $this->find($request, $uid);
        $places = $this->schedule->isOn($event) ? $this->schedule->doorPlaces($event) : [];
        $at = (string) $request->query('at', '');
        if ($places !== [] && ! isset($places[$at])) {
            $at = (string) $this->schedule->defaultDoorPlace($event);
        }

        return view('event::manage.check-in', [
            'event' => $event,
            'places' => $places,
            'at' => $places === [] ? '' : $at,
            'counts' => $this->schedule->doorCounts($event, $this->door->place($event, $at) ?: null),
            'manages' => EventAccess::canManageEvent($request->user(), $event),
            'tabs' => [], // not those of the event list
        ]);
    }

    /** The people of a scanned pass (or a typed code), each in or still to come. It saves nothing. */
    public function pass(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $place = $this->door->place($event, (string) $request->input('at'));
        if ($place === false) {
            return $this->refused(TicketCode::STALE_PLACE, 'stale_place');
        }
        $code = (string) $request->input('code');
        $registration = TicketCode::find($event, $code);
        if (! $registration instanceof EventRegistration) {
            return $this->refused(TicketCode::why($registration, $code), $registration);
        }
        if ($why = TicketCode::notConfirmed($registration)) {
            return $this->refused($why, 'not_confirmed');
        }
        if ($this->door->seats($registration, $place) === 0) {
            return $this->refused($registration->displayName().' has no seat at '.$place->title.'.', 'no_seat');
        }

        return ApiResponse::success($this->door->pass($registration, $place))->header('Cache-Control', 'no-store');
    }

    private function refused(string $message, string $code): JsonResponse
    {
        return ApiResponse::error($message, 422, ['code' => $code]);
    }

    /** Another organisation's event looks like a missing one. */
    private function find(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::may($request->user(), $event, EventCrew::CHECK_IN), 404);

        return $event;
    }
}
