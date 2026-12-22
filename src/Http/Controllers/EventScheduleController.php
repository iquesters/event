<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Models\EventSession;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\ScheduleForms;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Days and sessions of an event (Schedule pack), for the organisers (website
 * only): /events/manage/{uid}/schedule with the setting, and the generic tables
 * event-days, event-rooms and event-sessions with their forms.
 */
class EventScheduleController extends Controller
{
    use Loggable;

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

    /** The setting: ask which days people come. */
    public function settings(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $old = clone $event;
        $event->update(['ask_days' => $request->boolean('ask_days')]);
        EventActivity::eventChanged($event, $old, array_keys($event->getChanges()), (int) $request->user()->id);
        static::logInfo('Schedule setting saved', ['event' => $event->uid, 'by' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => $event->ask_days ? 'People will be asked which days they come.' : 'Saved.']);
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

    /** {uid} = the day. */
    public function updateDay(Request $request, string $uid): JsonResponse
    {
        $day = EventDay::query()->where('uid', $uid)->firstOrFail();
        $event = $this->managed($request, $day->event);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'capacity' => ['nullable', 'integer', 'min:1'],
        ]);
        $day = $this->schedule->saveDay($day, $data);

        return response()->json(['success' => true, 'message' => 'Day saved.', 'data' => $this->schedule->dayRow($day, $event, $this->schedule->dayCounts($event))]);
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

    public function storeRoom(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $room = $this->schedule->saveRoom($event, null, $request->validate($this->roomRules()));
        session()->flash('success', "{$room->name} added.");

        return response()->json(['success' => true, 'message' => 'Room added.', 'redirect_url' => route('events.manage.schedule', $event->uid).'#rooms'], 201);
    }

    /** {uid} = the room. */
    public function updateRoom(Request $request, string $uid): JsonResponse
    {
        $room = EventRoom::query()->where('uid', $uid)->firstOrFail();
        $event = $this->managed($request, $room->event);
        $room = $this->schedule->saveRoom($event, $room, $request->validate($this->roomRules()));

        return response()->json(['success' => true, 'message' => 'Room saved.', 'data' => $this->schedule->roomRow($room)]);
    }

    public function deleteRoom(Request $request, string $uid): JsonResponse
    {
        $room = EventRoom::query()->where('uid', $uid)->firstOrFail();
        $event = $this->managed($request, $room->event);
        $room->delete();
        static::logInfo('Room deleted', ['event' => $event->uid, 'room' => $room->uid, 'by' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => 'Room deleted. Its sessions have no room now.', 'redirect_url' => route('events.manage.schedule', $event->uid).'#rooms']);
    }

    /** The session form's rooms. {uid}: the event (a new session), or a session. */
    public function roomOptions(Request $request, string $uid): JsonResponse
    {
        $event = Event::query()->where('uid', $uid)->first()
            ?? EventSession::query()->where('uid', $uid)->firstOrFail()->event;
        $event = $this->managed($request, $event);

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'No room'],
            ...$event->rooms()->get()->map(fn (EventRoom $r) => ['value' => $r->uid, 'label' => $r->name])->all(),
        ]]);
    }

    private function roomRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'capacity' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    // ---- Sessions ----

    public function sessions(Request $request, string $uid): JsonResponse
    {
        return $this->page($this->event($request, $uid)->sessions()->with(['room', 'day'])->get()->map(fn (EventSession $s) => $this->schedule->sessionRow($s))->all());
    }

    public function session(Request $request, string $uid, string $session): JsonResponse
    {
        return ApiResponse::success($this->schedule->sessionRow($this->event($request, $uid)->sessions()->where('uid', $session)->firstOrFail()));
    }

    public function storeSession(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $session = $this->schedule->saveSession($event, null, $request->validate($this->sessionRules()), (int) $request->user()->id);
        static::logInfo('Session added', ['event' => $event->uid, 'session' => $session->uid]);
        session()->flash('success', "{$session->title} added.");

        return response()->json(['success' => true, 'message' => 'Session added.', 'redirect_url' => route('events.manage.schedule', $event->uid).'#sessions'], 201);
    }

    /** {uid} = the session. */
    public function updateSession(Request $request, string $uid): JsonResponse
    {
        $session = EventSession::query()->where('uid', $uid)->firstOrFail();
        $event = $this->managed($request, $session->event);
        $session = $this->schedule->saveSession($event, $session, $request->validate($this->sessionRules()), (int) $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Session saved.', 'data' => $this->schedule->sessionRow($session->fresh())]);
    }

    public function deleteSession(Request $request, string $uid): JsonResponse
    {
        $session = EventSession::query()->where('uid', $uid)->firstOrFail();
        $event = $this->managed($request, $session->event);
        $reserved = $this->schedule->reservedSeats($session);
        $session->delete();
        ActivityLog::record('event.session_deleted', $session, ['event' => $event->uid, 'reserved_seats' => $reserved], (int) $event->organisation_id);
        static::logInfo('Session deleted', ['event' => $event->uid, 'session' => $session->uid, 'reserved' => $reserved, 'by' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => 'Session deleted.', 'redirect_url' => route('events.manage.schedule', $event->uid).'#sessions']);
    }

    private function sessionRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date'],
            'room' => ['nullable', 'string', 'max:40'],
            'speakers' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:5000'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'online_url' => ['nullable', 'url', 'max:500'],
        ];
    }

    // ----

    /** The generic table's answer: every row (an event has few days, rooms and sessions). */
    private function page(array $rows): JsonResponse
    {
        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    /** An event the user manages with the Schedule pack on; anything else looks missing. */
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
