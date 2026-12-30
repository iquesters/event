<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Services\AgendaBoard;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Run the agenda (Agenda pack), the page of the organisers and the crew with that duty on the day, made for a phone:
 *   GET /events/manage/{uid}/agenda             the page
 *   GET /events/manage/{uid}/agenda/data?day=   the agenda now (AgendaBoard::run)
 * It only reads. Each press is saved through the business entity event-agenda (AgendaRun).
 */
class EventAgendaController extends Controller
{
    public function __construct(private EventSchedule $schedule, private AgendaBoard $board) {}

    public function show(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);
        $this->schedule->syncDays($event);

        return view('event::manage.agenda-run', ['event' => $event, 'agenda' => $this->board->run($event, $this->day($request, $event)), 'manages' => EventAccess::canManageEvent($request->user(), $event)]);
    }

    public function data(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);

        return ApiResponse::success($this->board->run($event, $this->day($request, $event)))->header('Cache-Control', 'no-store');
    }

    /** The day asked for; none: the one the board opens on. */
    private function day(Request $request, Event $event): ?EventDay
    {
        $uid = (string) $request->query('day', '');

        return $uid !== '' ? $event->days()->where('uid', $uid)->firstOrFail() : null;
    }

    /** An event with Agenda on whose agenda the user runs; anything else looks missing. */
    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::may($request->user(), $event, EventCrew::AGENDA) && $this->schedule->isOn($event), 404);

        return $event;
    }
}
