<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * What the list of an event's crew reads, for its admins: the generic table event-crew at
 * /list/{table}?event={uid} (EventTables::crewUrl()), its forms event-crew-add and event-crew-edit.
 * Nothing is saved here: the forms save through the business entity event-crew (EventCrewRules).
 */
class EventCrewController extends Controller
{
    /** The table's rows: everyone (an event has few crew). */
    public function data(Request $request): JsonResponse
    {
        $uid = $request->query('event');
        $rows = $this->crew($this->event($request, is_string($uid) ? $uid : ''))->orderBy('id')->get()->map(EventCrewRules::row(...))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    /** One row (the table's record address: {data_url}/{crew}), also the form's values. */
    public function record(Request $request, string $crew): JsonResponse
    {
        $member = EventCrewMember::query()->with(['event', 'user', 'duties', 'metas'])->where('uid', $crew)->firstOrFail();
        abort_unless($member->event && EventAccess::canManageEvent($request->user(), $member->event), 404);

        return ApiResponse::success(EventCrewRules::row($member));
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
        return EventCrewMember::query()->with(['event', 'user', 'duties', 'metas'])->where('event_id', $event->id);
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
