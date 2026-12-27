<?php

namespace Iquesters\Event\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventRegistrar;
use Iquesters\Event\Support\PassesLeft;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Registering for an event from an app (Bearer token): the same form, rules and code as
 * the website's event page, so both ask the same questions and check them the same way.
 *
 *   GET  /api/event/v1/me/events/{uid}/registration  the form (a form schema), filled in from
 *                                                    their account, and where they stand
 *   POST /api/event/v1/me/events/{uid}/quote         a paid event: the total as filled in so far
 *   POST /api/event/v1/me/events/{uid}/register      register (free), or register and make the
 *                                                    order to pay (paid)
 */
class RegisterApiController extends Controller
{
    public function __construct(
        private EventRegistrar $registrar,
        private EventPaidRegistrar $paid,
        private EventSeating $seating,
    ) {}

    public function form(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        $event = $this->find($request, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }

        $registration = $this->registrar->registrationOf($user, $event);
        // In the app's own word for a ticket (setting ticket_word, e.g. "Pass"), as the website's forms.
        $form = EventForms::served($event->is_paid ? EventForms::paidRegistration($event, false) : EventForms::registration($event));
        $passes = PassesLeft::of($event, (int) $user->getAuthIdentifier());
        $closed = $passes['sold_out'] ? 'Sold out.' : $event->registrationClosedReason();

        return ApiResponse::success([
            'kind' => $event->is_paid ? 'paid' : 'free',
            'may_register' => ! $registration && $closed === null && EventAccess::mayRegister($user, $event),
            // Why not: already registered, registration closed, or members only.
            'reason' => match (true) {
                $registration !== null => "You're already registered.",
                $closed !== null => $closed,
                ! EventAccess::mayRegister($user, $event) => 'Only members of '.($event->organisation?->name ?? 'the organisation').' can register.',
                default => null,
            },
            'registration' => $registration ? $this->registrationCard($registration) : null,
            // Venue and seating: the form's "seats" section is where the seat map goes.
            'seating' => $this->seating->isOn($event),
            // The form schema the website's event page draws (fields, sections, showWhen…).
            'form' => [
                'fields' => $event->is_paid ? PassesLeft::inForm($form['fields'], $event, $passes['tickets']) : $form['fields'],
                'submit_label' => $event->is_paid ? 'Continue' : ($form['submitButtonLabel'] ?? 'Register'),
            ],
            // Filled in from their account.
            'values' => $event->is_paid ? EventForms::paidPrefill($event, $user) : ['guests' => 0],
        ], 'Registration form.');
    }

    public function quote(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        if ($event?->isBookedElsewhere()) {
            return ApiResponse::validationError([], (string) $event->registrationClosedReason());
        }
        if (! $event || ! $event->is_paid) {
            return ApiResponse::notFound('Event not found.');
        }

        return ApiResponse::success($this->paid->quote($event, $request->all(), $request->user()), 'Total.');
    }

    public function register(Request $request, string $uid): JsonResponse
    {
        $user = $request->user();
        $event = $this->find($request, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }
        if ($existing = $this->registrar->registrationOf($user, $event)) {
            return ApiResponse::success($this->registrationCard($existing) + ['message' => "You're already registered."], "You're already registered.");
        }
        if (! EventAccess::mayRegister($user, $event)) {
            return ApiResponse::validationError([], 'Only members of '.($event->organisation?->name ?? 'the organisation').' can register.');
        }

        try {
            if ($event->is_paid) {
                $validator = Validator::make($request->all(), EventPaidRegistrar::rules($event), EventPaidRegistrar::messages($event));
                if ($validator->fails()) {
                    return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
                }
                $registration = $this->paid->register($event, $validator->validated(), $user);
                $message = $registration->order?->isPaid() ? "You're registered." : 'Registered: now pay '.$registration->order?->reference.' to confirm.';
            } else {
                $validator = Validator::make($request->all(), [
                    'guests' => ['nullable', 'integer', 'min:0', 'max:'.EventRegistration::MAX_GUESTS],
                    'note' => ['nullable', 'string', 'max:500'],
                    // Schedule: the days they come (when the event asks).
                    'days' => ['nullable', 'array'],
                    'days.*' => ['nullable', 'string', 'max:40'],
                    // Food: how many of each (when the event has it).
                    ...EventMeals::countRules(),
                    // Seating: the seats chosen (one for each person), else the best left.
                    'seats' => ['nullable', 'array', 'max:'.(EventRegistration::MAX_GUESTS + 1)],
                    'seats.*' => ['nullable', 'string', 'max:80'],
                ]);
                if ($validator->fails()) {
                    return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
                }
                $registration = $this->registrar->register($user, $event, (int) ($request->input('guests') ?? 0), $request->input('note'), $request->input('days'), $request->input('seats'), $validator->validated());
                $message = "You're registered.";
            }
        } catch (OrderException $e) {
            return ApiResponse::validationError($e->errors ?? [], $e->getMessage());
        } catch (ValidationException $e) {
            // Schedule: a day full, or none chosen.
            return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }

        return ApiResponse::success($this->registrationCard($registration->fresh(['order'])) + ['message' => $message], $message);
    }

    /**
     * Venue and seating: keep the chosen seats (keys from the seat map) for a few
     * minutes while the form is filled in; earlier ones go back. Seats someone
     * else got first come back under "taken".
     */
    public function holdSeats(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        if ($event?->isBookedElsewhere()) {
            return ApiResponse::validationError([], (string) $event->registrationClosedReason());
        }
        if (! $event || ! $this->seating->isOn($event)) {
            return ApiResponse::notFound('This event has no seat map.');
        }
        $validator = Validator::make($request->all(), [
            'seats' => ['present', 'array', 'max:'.(EventRegistration::MAX_GUESTS + 1)],
            'seats.*' => ['string', 'max:80'],
        ]);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
        }
        $held = $this->seating->hold($event, (int) $request->user()->id, $request->input('seats', []));

        return ApiResponse::success($held, $held['taken'] ? 'Someone else just took some of those seats.' : 'Seats kept for '.EventBooking::holdMinutes().' minutes.');
    }

    /** @return array<string, mixed> */
    private function registrationCard(EventRegistration $registration): array
    {
        return [
            'uid' => $registration->uid,
            'status' => $registration->status,
            'status_label' => $registration->statusLabel(),
            'order_uid' => $registration->order?->uid,
            'to_pay' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT,
            // The time to book: payment details not sent by then, it's cancelled (null: no time).
            'pay_by' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT ? $registration->pay_by?->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
        ];
    }

    /** An event they may not see looks like a missing one. */
    private function find(Request $request, string $uid): ?Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->first();

        return $event && EventAccess::canSee($request->user(), $event) ? $event : null;
    }
}
