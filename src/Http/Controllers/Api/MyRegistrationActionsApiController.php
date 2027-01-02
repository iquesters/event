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
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventRegistrar;
use Iquesters\Event\Support\EventRegistrationEditor;
use Iquesters\Event\Support\FeedbackGuard;
use Iquesters\Event\Support\RegistrationActions;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * The registrant's own actions from an app (Bearer token), the same rules and code as
 * the website's event page. Forms are the website's form schemas, with their values.
 *
 *   POST /me/events/{uid}/cancel        cancel the registration
 *   GET  /me/events/{uid}/change        paid, before going on to pay: the form to change who comes
 *   POST /me/events/{uid}/change        save it (the same order, at today's prices)
 *   GET  /me/events/{uid}/details       correct names, mobiles, meals… (until registration closes)
 *   PUT  /me/events/{uid}/details       save them
 *   GET  /me/events/{uid}/feedback      the event's first open feedback form on one page, or why it's closed
 *   POST /me/events/{uid}/feedback      send it (q{question id} => answer)
 */
class MyRegistrationActionsApiController extends Controller
{
    public function __construct(
        private EventRegistrar $registrar,
        private EventPaidRegistrar $paid,
        private EventFeedback $feedback,
    ) {}

    public function cancel(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->registration($request, $uid);
        if (! $registration) {
            return ApiResponse::notFound('You have no registration for this event.');
        }
        if (! RegistrationActions::mayCancel($registration)) {
            return ApiResponse::validationError([], $this->whyNotCancel($registration));
        }

        try {
            if ($registration->order_id) {
                $this->paid->cancel($registration, (int) $request->user()->getAuthIdentifier(), 'Cancelled by the registrant');
            } else {
                $this->registrar->cancel($request->user(), $event);
            }
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }

        return ApiResponse::success(['uid' => $registration->uid, 'status' => EventRegistration::STATUS_CANCELLED], 'Your registration is cancelled.');
    }

    public function changeForm(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->registration($request, $uid);
        if (! $registration || ! $event->is_paid || ! EventPaidRegistrar::mayChange($registration)) {
            return ApiResponse::validationError([], $registration && $event->is_paid ? EventPaidRegistrar::whyNotChange($registration) : 'This registration can no longer be changed here.');
        }
        // The form follows what's on sale now (as the website's page does).
        $form = EventForms::served(EventForms::paidChange($event));

        return ApiResponse::success([
            'form' => ['fields' => $form['fields'], 'submit_label' => 'Save changes'],
            'values' => $registration->hasPeople() ? EventRegistrationEditor::changeFormData($registration) : [],
            // Venue and seating: the seats come first, as when registering (the seat map shows
            // this registration's seats as theirs, already chosen).
            'seating' => app(EventSeating::class)->isOn($event),
        ], 'Change who comes.');
    }

    public function change(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->registration($request, $uid);
        if (! $registration || ! $event->is_paid || ! EventPaidRegistrar::mayChange($registration)) {
            return ApiResponse::validationError([], $registration && $event->is_paid ? EventPaidRegistrar::whyNotChange($registration) : 'This registration can no longer be changed here.');
        }
        $rules = EventPaidRegistrar::rules($event);
        $rules['accept_terms'] = ['nullable']; // agreed when registering
        $validator = Validator::make($request->all(), $rules, EventPaidRegistrar::messages($event));
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
        }

        try {
            $registration = $this->paid->change($registration, $validator->validated(), $request->user());
        } catch (OrderException $e) {
            return ApiResponse::validationError($e->errors ?? [], $e->getMessage());
        } catch (ValidationException $e) {
            // Schedule: a day full, or none chosen.
            return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first() ?? $e->getMessage());
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        }
        $order = $registration->order;
        $message = $order?->isPaid() ? "You're registered." : 'Changes saved: the total is now ₹'.number_format((float) $order?->total, 2).'.';

        return ApiResponse::success([
            'uid' => $registration->uid,
            'status' => $registration->status,
            'order_uid' => $order?->uid,
            'to_pay' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT,
            // The time to book carries on (a change doesn't start it again).
            'pay_by' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT ? $registration->pay_by?->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'message' => $message,
        ], $message);
    }

    public function detailsForm(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->registration($request, $uid);
        if (! $registration || ! EventRegistrationEditor::mayEdit($request->user(), $registration)) {
            return ApiResponse::validationError([], 'Registration has closed: please contact the organisers to change your details.');
        }
        $form = EventForms::served(EventRegistrationEditor::form($event, false));

        return ApiResponse::success([
            'form' => ['fields' => $form['fields'], 'submit_label' => $form['submitButtonLabel'] ?? 'Save'],
            'values' => EventRegistrationEditor::formData($registration),
        ], 'Your details.');
    }

    public function details(Request $request, string $uid): JsonResponse
    {
        [$event, $registration] = $this->registration($request, $uid);
        if (! $registration || ! EventRegistrationEditor::mayEdit($request->user(), $registration)) {
            return ApiResponse::validationError([], 'Registration has closed: please contact the organisers to change your details.');
        }

        try {
            app(EventRegistrationEditor::class)->update($registration, $request->all(), $request->user(), false);
        } catch (ValidationException $e) {
            return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first() ?? 'Please check the form.');
        }

        return ApiResponse::success(['uid' => $registration->uid], 'Your details are saved.');
    }

    public function feedbackForm(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }
        $reason = $this->feedback->closedReason($request->user(), $event);

        return ApiResponse::success([
            'open' => $reason === null,
            'reason' => $reason,
            'form' => $reason === null ? ['fields' => EventForms::feedback($event)['fields'], 'submit_label' => 'Send feedback'] : null,
        ], 'Feedback.');
    }

    public function sendFeedback(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }
        $answers = [];
        foreach ($this->feedback->firstOpen($event)?->questions()->pluck('id') ?? [] as $id) {
            $answers[$id] = $request->input('q'.$id);
        }

        try {
            $this->feedback->submit($request->user(), $event, $answers, $request->boolean('anonymous'), $request->boolean('wall'), FeedbackGuard::visitor($request), $request->boolean('wall_name'));
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        } catch (ValidationException $e) {
            // answers.{id} is q{id} in the form.
            $errors = collect($e->errors())->mapWithKeys(fn ($m, $k) => [preg_replace('/^answers\.(\d+)$/', 'q$1', $k) => $m])->all();

            return ApiResponse::validationError($errors, 'Please check the highlighted questions.');
        }

        return ApiResponse::success(null, 'Thank you for your feedback.');
    }

    private function whyNotCancel(EventRegistration $registration): string
    {
        $order = $registration->order;

        return match (true) {
            $registration->event->isPast() => 'The event is over.',
            $registration->event->status === Event::STATUS_CANCELLED => 'The event is cancelled.',
            $order && $order->isPaid() && (float) $order->total > 0 => 'This registration is paid. Please contact the organisers to cancel it.',
            ! $registration->isActive() => 'This registration is already cancelled.',
            default => EventBooking::closedReason('cancelled'),
        };
    }

    /** @return array{0: ?Event, 1: ?EventRegistration} the event and the person's active registration */
    private function registration(Request $request, string $uid): array
    {
        $event = $this->event($request, $uid);
        $registration = $event ? $this->registrar->registrationOf($request->user(), $event)?->setRelation('event', $event) : null;

        return [$event, $registration];
    }

    /** An event they may not see looks like a missing one. */
    private function event(Request $request, string $uid): ?Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->first();

        return $event && EventAccess::canSee($request->user(), $event) ? $event : null;
    }
}
