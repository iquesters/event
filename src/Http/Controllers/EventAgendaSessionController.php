<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventAccess;

/**
 * The event page's Agenda buttons (website): reserve seats at a limited
 * session, give them back, and change the days one comes. The apps use the
 * same actions through the API (MyScheduleApiController).
 */
class EventAgendaSessionController extends Controller
{
    public function __construct(private EventSchedule $schedule) {}

    /** {uid} = the session. */
    public function reserve(Request $request, string $uid): JsonResponse
    {
        [$session, $registration] = $this->find($request, $uid);
        $seats = (int) ($request->validate(['seats' => ['nullable', 'integer', 'min:1', 'max:100']])['seats'] ?? 1);
        try {
            $reservation = $this->schedule->reserve($registration, $session, max(1, $seats));
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => ['seats' => [$e->getMessage()]]], 422);
        }
        $message = $reservation->seats > 1 ? "{$reservation->seats} seats reserved at {$session->title}." : "Seat reserved at {$session->title}.";
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.show', $session->event->uid).'#schedule']);
    }

    /** {uid} = the session. */
    public function unreserve(Request $request, string $uid): JsonResponse
    {
        [$session, $registration] = $this->find($request, $uid);
        try {
            $this->schedule->cancelReservation($registration, $session);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        session()->flash('success', "Your seat at {$session->title} is given back.");

        return response()->json(['success' => true, 'message' => 'Seat given back.', 'redirect_url' => route('events.show', $session->event->uid).'#schedule']);
    }

    /** {uid} = the event: the days they come. */
    public function days(Request $request, string $uid): JsonResponse
    {
        $event = Event::query()->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canSee($request->user(), $event), 404);
        $registration = $this->registrationOf($request, $event);
        abort_unless($registration, 404);
        try {
            $this->schedule->changeDays($registration->setRelation('event', $event), $request->input('days'));
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        session()->flash('success', 'Your days are saved.');

        return response()->json(['success' => true, 'message' => 'Days saved.', 'redirect_url' => route('events.show', $event->uid).'#schedule']);
    }

    /** @return array{0: EventAgendaSession, 1: EventRegistration} the session and the signed-in person's registration for its event */
    private function find(Request $request, string $uid): array
    {
        $session = EventAgendaSession::query()->with('event')->where('uid', $uid)->firstOrFail();
        abort_unless($session->event && EventAccess::canSee($request->user(), $session->event), 404);
        $registration = $this->registrationOf($request, $session->event);
        abort_unless($registration, 422, 'Register for the event first.');

        return [$session, $registration->setRelation('event', $session->event)];
    }

    private function registrationOf(Request $request, Event $event): ?EventRegistration
    {
        return EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->first();
    }
}
