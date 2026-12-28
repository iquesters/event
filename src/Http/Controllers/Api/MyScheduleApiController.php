<?php

namespace Iquesters\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\PublicEvents;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Schedule for the apps and the website (signed in):
 *
 *   POST /api/event/v1/me/events/{uid}/sessions/{session}/reserve   {seats}
 *   POST /api/event/v1/me/events/{uid}/sessions/{session}/cancel
 *   PUT  /api/event/v1/me/events/{uid}/days                         {days: [day uids]}
 *
 * Each answers the event's schedule as it is now (the same as the public
 * event's "schedule"), so the screen redraws from it.
 */
class MyScheduleApiController extends Controller
{
    public function __construct(private EventSchedule $schedule) {}

    public function reserve(Request $request, string $uid, string $session): JsonResponse
    {
        [$event, $registration] = $this->find($request, $uid);
        if (! $registration) {
            return ApiResponse::validationError([], 'Register for the event first.');
        }
        $target = $event->agendaSessions()->where('uid', $session)->first();
        if (! $target) {
            return ApiResponse::notFound('Session not found.');
        }
        $seats = max(1, (int) ($request->input('seats') ?? 1));
        try {
            $reservation = $this->schedule->reserve($registration, $target, $seats);
        } catch (\DomainException $e) {
            return ApiResponse::validationError(['seats' => [$e->getMessage()]], $e->getMessage());
        }
        $message = $reservation->seats > 1 ? "{$reservation->seats} seats reserved." : 'Seat reserved.';

        return ApiResponse::success($this->answer($event, $registration), $message);
    }

    public function cancel(Request $request, string $uid, string $session): JsonResponse
    {
        [$event, $registration] = $this->find($request, $uid);
        $target = $event->agendaSessions()->where('uid', $session)->first();
        if (! $registration || ! $target) {
            return ApiResponse::notFound('Session not found.');
        }
        try {
            $this->schedule->cancelReservation($registration, $target);
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }

        return ApiResponse::success($this->answer($event, $registration), 'Seat given back.');
    }

    public function days(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->find($request, $uid);
        if (! $registration) {
            return ApiResponse::validationError([], 'Register for the event first.');
        }
        try {
            $this->schedule->changeDays($registration, $request->input('days'));
        } catch (ValidationException $e) {
            return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }

        return ApiResponse::success($this->answer($event, $registration->fresh()), 'Your days are saved.');
    }

    /** @return array{0: Event, 1: ?EventRegistration} */
    private function find(Request $request, string $uid): array
    {
        $event = PublicEvents::find($request->user(), $uid);
        abort_unless($event && $this->schedule->isOn($event), 404, 'Event not found.');
        $registration = EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->first();

        return [$event, $registration?->setRelation('event', $event)];
    }

    private function answer(Event $event, EventRegistration $registration): array
    {
        return [
            'schedule' => $this->schedule->payload($event, $registration),
            'my_schedule' => $this->schedule->mySchedule($registration),
        ];
    }
}
