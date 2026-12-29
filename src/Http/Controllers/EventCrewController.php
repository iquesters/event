<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * An event's crew, for its admins: /events/manage/{uid}/crew with the crew's link, the form
 * event-crew-add and the generic table event-crew (a row opens the form event-crew-edit). It saves
 * nothing: the forms save through the business entity event-crew (EventCrewRules).
 */
class EventCrewController extends Controller
{
    public function index(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);

        return view('event::manage.crew', [
            'event' => $event,
            'link' => route('events.crew.show', $event->uid),
            // Without a module that makes accounts nobody can be added.
            'addFormId' => Accounts::available() ? EventForms::CREW_ADD : null,
            'table' => EventTables::ensureCrew(),
            'dataUrl' => route('events.manage.crew.data', $event->uid, false),
        ]);
    }

    /** The table's rows: everyone (an event has few crew). */
    public function data(Request $request, string $uid): JsonResponse
    {
        $rows = $this->crew($this->event($request, $uid))->orderBy('id')->get()->map(EventCrewRules::row(...))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    /** One row (the table's record address: {data_url}/{crew}), also the form's values. */
    public function record(Request $request, string $uid, string $crew): JsonResponse
    {
        return ApiResponse::success(EventCrewRules::row($this->crew($this->event($request, $uid))->where('uid', $crew)->firstOrFail()));
    }

    /** The forms' tick boxes: the duties the event has. {uid}: the event (adding someone), or a crew member. */
    public function duties(Request $request, string $uid): JsonResponse
    {
        $event = Event::query()->where('uid', $uid)->first()
            ?? EventCrewMember::query()->where('uid', $uid)->firstOrFail()->event;
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);
        $offered = EventCrew::offered($event);

        return response()->json(['success' => true, 'data' => array_map(fn (string $duty, string $label) => ['value' => $duty, 'label' => $label], array_keys($offered), $offered)]);
    }

    private function crew(Event $event)
    {
        return EventCrewMember::query()->with(['event', 'user', 'duties'])->where('event_id', $event->id);
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
