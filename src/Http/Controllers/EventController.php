<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\BookingVisits;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventRegistrar;
use Iquesters\Event\Support\EventRegistrationEditor;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Organisation\Support\OrganisationAccess;
use Iquesters\Organisation\Support\OrganisationContext;

/**
 * The members' side: events of their organisations, the event page, and
 * registering or cancelling.
 */
class EventController extends Controller
{
    public function __construct(private EventRegistrar $registrar, private OrganisationContext $context, private EventFeedback $feedback, private EventPaidRegistrar $paid) {}

    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        // Attendee pages on the public site (public_pages off, e.g. host.shoz.in): an organiser
        // (also a member somewhere) is here to run events, so Manage events; anyone else goes to
        // the public site, as the other attendee pages do.
        if (! PublicSite::pagesOn('event')) {
            if (EventAccess::canManage($user)) {
                return redirect()->route('events.manage.index');
            }
            abort_unless(PublicSite::isElsewhere(), 404);

            return redirect()->away(PublicSite::url($request->getRequestUri()));
        }
        // The organisation they work in (header switcher), else all of theirs.
        $organisationIds = $this->context->id($user)
            ? [$this->context->id($user)]
            : array_unique([...OrganisationAccess::memberOrganisationIds($user), ...EventAccess::manageableOrganisationIds($user)]);
        $past = $request->query('when') === 'past';

        $events = Event::query()
            ->with('organisation:id,uid,name')
            ->whereIn('organisation_id', $organisationIds)
            ->whereIn('status', [Event::STATUS_PUBLISHED, Event::STATUS_CANCELLED])
            ->when($past,
                fn ($q) => $q->where('starts_at', '<', now()->startOfDay())->orderByDesc('starts_at'),
                fn ($q) => $q->where('starts_at', '>=', now()->startOfDay())->orderBy('starts_at'))
            ->paginate(12)
            ->withQueryString();

        $mine = EventRegistration::query()
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->whereIn('event_id', $events->pluck('id'))
            ->pluck('event_id')
            ->all();

        return view('event::events.index', compact('events', 'mine', 'past'));
    }

    public function show(Request $request, BookingVisits $visits, string $uid): View
    {
        $event = $this->find($request, $uid);
        $user = $request->user();
        if ($event->isBookedElsewhere() && ! EventAccess::canManageEvent($user, $event)) {
            $visits->fromRequest($event, EventBookingVisit::VIEW, EventBookingVisit::PLACES[0], $request);
        }
        // A booking whose time ran out is cancelled first: the page doesn't offer to pay it.
        if ($user) {
            app(EventBooking::class)->expireDue($event);
        }
        $registration = $this->registrar->registrationOf($user, $event);
        // Before going on to pay, they may still change who comes.
        $mayChange = $registration && $event->is_paid && EventPaidRegistrar::mayChange($registration->setRelation('event', $event));
        // Correcting their details (names, mobiles, meals…), until registration closes.
        $mayEdit = $registration && EventRegistrationEditor::mayEdit($user, $registration->setRelation('event', $event));

        $schedule = app(EventSchedule::class);
        $active = $registration?->setRelation('event', $event);

        return view('event::events.show', [
            'event' => $event,
            'registration' => $registration,
            // The free registration form (the event's own when it asks which days people come).
            'registrationFormId' => $event->is_paid ? null : EventForms::registrationFormFor($event),
            // Schedule: the days and sessions, the seats they reserved, and changing their days.
            'schedule' => $schedule->payload($event, $active),
            'mySchedule' => $active ? $schedule->mySchedule($active) : [],
            'myDaysFormId' => $active && ! $event->isPast() ? EventForms::myDaysFormFor($event) : null,
            'myDaysFormData' => $active ? ['days' => $event->days()->whereIn('id', $registration->dayIds() ?? $event->days()->pluck('id')->all())->pluck('uid')->all()] : null,
            'paidFormId' => $event->is_paid ? EventForms::paidRegistrationSlug($event) : null,
            // Venue and seating: where each of them sits ("Stalls A12 (Gate 2)").
            'seats' => $registration ? app(EventSeating::class)->labels($registration) : [],
            'prices' => $event->is_paid ? EventPaidRegistrar::prices($event) : [],
            'meal' => EventMeals::describe($event),
            'passes' => \Iquesters\Event\Support\PassesLeft::of($event, $user ? (int) $user->getAuthIdentifier() : null),
            'payUrl' => $registration?->order && ! $registration->order->isPaid() && Route::has('payment.pay')
                ? route('payment.pay', ['uid' => $registration->order->uid, 'return' => '/events/'.$event->uid])
                : null,
            // Prefill: their account.
            // Prefill: their account, and their membership details (e.g. their school records) when the membership module knows them.
            // Their name only when it's a real one (not guessed from their email at sign-up); else their membership record's, else empty.
            // Their mobile only when it is theirs (verified, or saved by them in Settings), as code + number.
            'paidFormData' => EventForms::paidPrefill($event, $user),
            // Closed: new people can still become members (membership on its own).
            'membershipUrl' => Route::has('community.membership') ? route('community.membership', ['organisation' => $event->organisation?->uid]) : null,
            'closedReason' => $event->registrationClosedReason(),
            // Correcting their details (names, mobiles, meals…), until registration closes.
            'editFormId' => $mayEdit ? EventRegistrationEditor::slug($event) : null,
            'editFormData' => $registration && $registration->hasPeople() ? EventRegistrationEditor::formData($registration) : null,
            // Change who comes (the same order, at today's prices), until the payment details are sent.
            'changeFormId' => $mayChange ? EventForms::paidChangeSlug($event) : null,
            'changeFormData' => $mayChange && $registration->hasPeople() ? EventRegistrationEditor::changeFormData($registration) : null,
            // Payment details sent: they can't cancel here (the organisers check them first).
            'mayCancel' => ! ($registration?->order && ! $registration->order->isPaid() && ! EventBooking::open($registration->order)),
            // The time to book: when it runs out, payment details not sent (null: no time).
            'payBy' => $registration?->status === EventRegistration::STATUS_AWAITING_PAYMENT ? $registration->pay_by : null,
            'mayRegister' => EventAccess::mayRegister($user, $event),
            'canManage' => EventAccess::canManageEvent($user, $event),
            // In person and online: the link only for those joining online once confirmed (and the organisers).
            'showOnlineLink' => ! $event->isHybrid() || EventAccess::canManageEvent($user, $event)
                || ($registration && $registration->status === EventRegistration::STATUS_REGISTERED && $registration->setRelation('event', $event)->anyOnline()),
            'feedbackClosed' => $this->feedback->closedReason($user, $event),
            'rating' => $event->isPast() ? $this->feedback->summary($event) : null,
        ]);
    }

    /** The registration form (form schema event-registration) posts here. */
    public function register(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $validated = $request->validate([
            'guests' => ['nullable', 'integer', 'min:0', 'max:'.EventRegistration::MAX_GUESTS],
            'note' => ['nullable', 'string', 'max:500'],
            // Schedule: the days they come (when the event asks).
            'days' => ['nullable', 'array'],
            'days.*' => ['nullable', 'string', 'max:40'],
            ...EventMeals::countRules(),
        ]);

        try {
            $this->registrar->register($request->user(), $event, (int) ($validated['guests'] ?? 0), $validated['note'] ?? null, $validated['days'] ?? null, meals: $validated);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->done($event, "You're registered.");
    }

    /** The paid registration form (event-paid-registration-{uid}) posts here: an order, then the pay page. */
    public function payRegister(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        abort_unless($event->is_paid, 404);

        // Already registered: straight to their payment (or the event page).
        if ($existing = $this->paid->activeRegistration($request->user(), $event)) {
            return $this->toPayment($event, $existing, "You're already registered.");
        }

        $data = $request->validate(EventPaidRegistrar::rules($event), EventPaidRegistrar::messages($event));

        try {
            $registration = $this->paid->register($event, $data, $request->user());
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->toPayment($event, $registration, $registration->order?->isPaid() ? "You're registered." : 'Registered: now pay '.$registration->order?->reference.' to confirm.');
    }

    /** Before going on to pay: change who comes (form schema event-paid-change-{uid}); back to the pay page. */
    public function changeRegistration(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        abort_unless($event->is_paid, 404);
        $registration = $this->paid->activeRegistration($request->user(), $event);
        if (! $registration) {
            return response()->json(['success' => false, 'message' => 'You have no registration for this event.'], 422);
        }
        $rules = EventPaidRegistrar::rules($event);
        $rules['accept_terms'] = ['nullable']; // agreed when registering
        $data = $request->validate($rules, EventPaidRegistrar::messages($event));

        try {
            $registration = $this->paid->change($registration->setRelation('event', $event), $data, $request->user());
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->toPayment($event, $registration, $registration->order?->isPaid() ? "You're registered." : 'Changes saved: the total is now ₹'.number_format((float) $registration->order?->total, 2).'.');
    }

    /** The total of the paid form as filled in so far (shown above the terms). */
    public function payQuote(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        abort_unless($event->is_paid, 404);

        return response()->json(['success' => true, 'data' => $this->paid->quote($event, $request->all(), $request->user())]);
    }

    /** The registrant corrects their details (form schema event-registration-edit-{uid}), until registration closes. */
    public function updateRegistration(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $registration = $this->paid->activeRegistration($request->user(), $event);
        if (! $registration || ! EventRegistrationEditor::mayEdit($request->user(), $registration->setRelation('event', $event))) {
            return response()->json(['success' => false, 'message' => $registration ? 'Registration has closed: please contact the organisers to change your details.' : 'You have no registration for this event.'], 422);
        }
        app(EventRegistrationEditor::class)->update($registration, $request->all(), $request->user(), false);

        return $this->done($event, 'Your details are saved.');
    }

    public function cancel(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        if ($event->is_paid && ($registration = $this->paid->activeRegistration($request->user(), $event)) && $registration->order_id) {
            try {
                $this->paid->cancel($registration, (int) $request->user()->id, 'Cancelled by the registrant');
            } catch (\DomainException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            return $this->done($event, 'Your registration is cancelled.');
        }
        $this->registrar->cancel($request->user(), $event);

        return $this->done($event, 'Your registration is cancelled.');
    }

    /** The form engine follows redirect_url; the event page then shows the message. */
    private function done(Event $event, string $message): JsonResponse
    {
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.show', $event->uid)]);
    }

    /** The pay page of the registration's order (when payment is installed and something is due), else the event page. */
    private function toPayment(Event $event, EventRegistration $registration, string $message): JsonResponse
    {
        $order = $registration->order;
        session()->flash('success', $message);
        $url = $order && ! $order->isPaid() && Route::has('payment.pay')
            ? route('payment.pay', ['uid' => $order->uid, 'return' => '/events/'.$event->uid])
            : route('events.show', $event->uid);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => $url]);
    }

    /** An event the user may not see looks like a missing one. */
    private function find(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canSee($request->user(), $event), 404);

        return $event;
    }
}
