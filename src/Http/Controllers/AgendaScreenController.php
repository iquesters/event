<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\AgendaBoard;
use Iquesters\Event\Services\EventSchedule;

/**
 * The agenda screen for the hall (no sign-in; the key is the address):
 *   GET /agenda/{key}        the screen
 *   GET /agenda/{key}/data   what it shows now (the page asks every 15 seconds)
 * Nothing about attendees, seats or online links (AgendaBoard::screen).
 */
class AgendaScreenController extends Controller
{
    public function __construct(private EventSchedule $schedule, private AgendaBoard $board) {}

    public function show(string $key): Response
    {
        $event = $this->byKey($key);

        return response()->view('event::screen.agenda', ['event' => $event, 'agenda' => $this->board->screen($event), 'dataUrl' => route('events.agenda.screen.data', $key)])
            ->header('Cache-Control', 'no-store');
    }

    public function data(string $key): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->board->screen($this->byKey($key))])->header('Cache-Control', 'no-store');
    }

    /** The agenda of an event people can see, with Agenda on; anything else looks missing. */
    private function byKey(string $key): Event
    {
        $event = Event::query()->where('agenda_key', $key)->first();
        abort_unless($event && $event->status !== Event::STATUS_DRAFT && $this->schedule->isOn($event), 404);

        return $event;
    }
}
