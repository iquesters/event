<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\ScheduleForms;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Days and sessions of an event (Agenda pack), for the organisers (website
 * only): /events/manage/{uid}/schedule with the setting, and the generic tables
 * event-days, event-rooms and event-agenda-sessions with their forms. It saves nothing: the
 * forms (ScheduleForms) save through foundation, by the rules AgendaPageRules lists.
 */
class EventScheduleController extends Controller
{
    public function __construct(private EventSchedule $schedule) {}

    public function index(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);
        $this->schedule->syncDays($event);

        return view('event::manage.schedule', [
            'event' => $event,
            'days' => $event->days()->count(),
            'settingsFormId' => ScheduleForms::SETTINGS,
            'roomFormId' => ScheduleForms::ROOM_ADD,
            'sessionFormId' => ScheduleForms::SESSION_ADD,
            'tables' => [
                'days' => [EventTables::ensureDays(), route('events.manage.schedule.days', $event->uid, false)],
                'rooms' => [EventTables::ensureRooms(), route('events.manage.schedule.rooms', $event->uid, false)],
                'sessions' => [EventTables::ensureSessions(), route('events.manage.schedule.sessions', $event->uid, false)],
            ],
        ]);
    }

    // ---- Days ----

    public function days(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $counts = $this->schedule->dayCounts($event);
        $attendance = $this->schedule->dayAttendance($event);
        $rows = $event->days()->get()->map(fn (EventDay $day) => $this->schedule->dayRow($day, $event, $counts, $attendance))->all();

        return $this->page($rows);
    }

    public function day(Request $request, string $uid, string $day): JsonResponse
    {
        $event = $this->event($request, $uid);

        return ApiResponse::success($this->schedule->dayRow($event->days()->where('uid', $day)->firstOrFail(), $event, $this->schedule->dayCounts($event), $this->schedule->dayAttendance($event)));
    }

    // ---- Rooms ----

    public function rooms(Request $request, string $uid): JsonResponse
    {
        return $this->page($this->event($request, $uid)->rooms()->get()->map(fn (EventRoom $room) => $this->schedule->roomRow($room))->all());
    }

    public function room(Request $request, string $uid, string $room): JsonResponse
    {
        return ApiResponse::success($this->schedule->roomRow($this->event($request, $uid)->rooms()->where('uid', $room)->firstOrFail()));
    }

    /** The session form's rooms, and those of Reschedule on Run the agenda. {uid}: the event, or a session. */
    public function roomOptions(Request $request, string $uid): JsonResponse
    {
        $event = Event::query()->where('uid', $uid)->first()
            ?? EventAgendaSession::query()->where('uid', $uid)->firstOrFail()->event;
        abort_unless($event && EventAccess::may($request->user(), $event, EventCrew::AGENDA) && $this->schedule->isOn($event), 404);

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'No room'],
            ...$event->rooms()->get()->map(fn (EventRoom $r) => ['value' => $r->uid, 'label' => $r->name])->all(),
        ]]);
    }

    // ---- Sessions ----

    public function sessions(Request $request, string $uid): JsonResponse
    {
        // The agenda is read once, for every row's status.
        $agenda = $this->schedule->agenda($this->event($request, $uid))->load('day');

        return $this->page($agenda->map(fn (EventAgendaSession $s) => $this->schedule->sessionRow($s))->all());
    }

    public function session(Request $request, string $uid, string $session): JsonResponse
    {
        $event = $this->event($request, $uid);

        return ApiResponse::success($this->schedule->openedSession($event, $event->agendaSessions()->where('uid', $session)->firstOrFail()));
    }

    /** The session as its form opens it. {uid} = the session. */
    public function showSession(Request $request, string $uid): JsonResponse
    {
        $session = EventAgendaSession::query()->where('uid', $uid)->firstOrFail();

        return ApiResponse::success($this->schedule->openedSession($this->managed($request, $session->event), $session));
    }

    // ----

    /** The generic table's answer: every row (an event has few days, rooms and sessions). */
    private function page(array $rows): JsonResponse
    {
        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    /** An event the user manages with Agenda on; anything else looks missing. */
    private function event(Request $request, string $uid): Event
    {
        return $this->managed($request, Event::query()->with('organisation')->where('uid', $uid)->firstOrFail());
    }

    private function managed(Request $request, ?Event $event): Event
    {
        abort_unless($event && EventAccess::canManageEvent($request->user(), $event) && $this->schedule->isOn($event), 404);

        return $event;
    }
}
