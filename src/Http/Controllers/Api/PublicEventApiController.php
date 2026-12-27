<?php

namespace Iquesters\Event\Http\Controllers\Api;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\BookingVisits;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\BookingLink;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventWords;
use Iquesters\Event\Support\PageWarnings;
use Iquesters\Event\Support\PassesLeft;
use Iquesters\Event\Support\PublicEvents;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * The events anyone may find, for the website's list page and the apps:
 * /api/event/v1/public/events (list) and /api/event/v1/public/events/{uid} (one).
 *
 * No sign-in needed. Signed in (the website's session, or an app's Bearer token), the
 * viewer also finds their organisations' members-only events, and sees which they
 * registered for. Who sees what: Support\PublicEvents.
 */
class PublicEventApiController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $page = PublicEvents::page($this->viewer($request), $filters, (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? PublicEvents::PER_PAGE));

        return ApiResponse::paginated($page->items(), $page->total(), $page->perPage(), $page->currentPage(), 'Events.');
    }

    /**
     * The filter sheet: GET /api/event/v1/public/events/facets with the same filters as the
     * list. Each section (when, price, how, type, city, organiser, availability) with its
     * options and how many events each would show, and the total.
     */
    public function facets(Request $request): JsonResponse
    {
        return ApiResponse::success(PublicEvents::facets($this->viewer($request), $this->filters($request)), 'Filters.');
    }

    /** The list's filters (see PublicEvents::query()); type, city and organisation take a list or "a,b". */
    private function filters(Request $request): array
    {
        $list = fn (string $key) => [$key => ['nullable', function ($attribute, $value, $fail) {
            if (! is_string($value) && ! (is_array($value) && array_is_list($value) && count($value) <= 30)) {
                $fail('Give one value, a list, or values separated by commas.');
            }
        }]];

        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'when' => ['nullable', Rule::in(PublicEvents::WHEN)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'tz' => ['nullable', 'string', 'max:64'],
            'mode' => ['nullable', Rule::in(PublicEvents::MODES)],
            'price' => ['nullable', Rule::in(PublicEvents::PRICES)],
            ...$list('type'),
            ...$list('city'),
            ...$list('organisation'),
            'available' => ['nullable', 'boolean'],
            'mine' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(PublicEvents::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
    }

    public function show(Request $request, string $uid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $event = PublicEvents::find($viewer, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }

        // A booking whose time ran out is cancelled first: the page doesn't offer to pay it.
        if ($viewer) {
            app(EventBooking::class)->expireDue($event);
        }
        $registration = $viewer ? EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $viewer->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->first() : null;
        // None now, but their last booking ran out of time: say so (not just Register again).
        $expired = $viewer && ! $registration ? EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $viewer->getAuthIdentifier())
            ->where('status', EventRegistration::STATUS_CANCELLED)
            ->latest('updated_at')->latest('id')
            ->first() : null;

        $passes = $this->passes($event, $viewer);

        $card = PublicEvents::card($event, $registration ? [(int) $event->id => $registration->status] : []);
        // Booked on another website: what the button opens (it counts the click).
        $card['booking']['open_url'] = BookingLink::openUrl($event, $viewer);

        return ApiResponse::success($card + [
            'description' => $event->description,
            'type' => $event->type,
            'maps_url' => $event->isOnline() ? null : $event->maps_url,
            'capacity' => $event->capacity,
            'seats_left' => $event->seatsLeft(),
            // Only while registration hasn't opened yet: the website and the app show it in the person's own time.
            'registration_opens_at' => $event->opensLater() ? $event->registration_opens_at->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'registration_closes_at' => $event->registration_closes_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            // Venue and seating: people choose their seats (GET .../seats is the map).
            'seating' => $seating = app(EventSeating::class)->isOn($event),
            'venue' => $seating ? ['name' => $event->seatingVenue?->name, 'address' => $event->seatingVenue?->address, 'city' => $event->seatingVenue?->city] : null,
            // Schedule: the days, each with its sessions; signed in, the viewer's days and seats (null: no schedule).
            'schedule' => app(EventSchedule::class)->payload($event, $registration?->setRelation('event', $event)),
            'tickets' => $event->is_paid ? array_values(array_map(fn (array $t) => [
                'name' => $t['name'],
                'price' => (float) $t['price'],
                // Early bird: its price later, and until when ("Early bird until …, then ₹600").
                'regular_price' => (float) $t['regular_price'],
                'price_note' => $t['price_note'],
                'left' => $t['left'],
                // How many are left, in words: available (null), filling_fast, low ("Only 3 left"), sold_out.
                'availability' => $passes['tickets'][$t['product_id']]['availability'] ?? PassesLeft::AVAILABLE,
                'availability_label' => $passes['tickets'][$t['product_id']]['label'] ?? null,
            ], $this->prices($event))) : [],
            // Food: {mode, price, required, label, note}; null: none.
            'meal' => EventMeals::describe($event),
            // The event as a whole; sold_out: nobody can register because of it (the button is off).
            'passes' => array_diff_key($passes, ['tickets' => true]),
            // Approved ("going"), and paid but the payment still being checked ("interested"), guests included.
            'going' => (int) $event->registrations()->where('status', EventRegistration::STATUS_REGISTERED)->sum(DB::raw('1 + guests')),
            'interested' => (int) $event->registrations()->where('status', EventRegistration::STATUS_UNDER_REVIEW)->sum(DB::raw('1 + guests')),
            'interested_word' => EventWords::interested(),
            'registration_status' => $registration?->status,
            // The viewer's registration (the app opens its pass, or Pay now, from it).
            'my_registration_uid' => $registration?->uid,
            // Waiting to pay: its time to book (UTC; null: no time limit).
            'my_pay_by' => $registration?->status === EventRegistration::STATUS_AWAITING_PAYMENT ? $registration->pay_by?->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            // No registration now because the last one wasn't paid in time: the note to show (null: none).
            'my_expired_note' => EventBooking::cancelNote($expired?->cancel_reason),
            // Registering happens on the website for now (members' page, with ?register=1).
            'register_url' => $event->isBookedElsewhere() ? BookingLink::pageUrl($event) : PublicSite::route('events.show', ['uid' => $event->uid, 'register' => 1]),
        ], 'Event.');
    }

    /**
     * POST /api/event/v1/public/events/{uid}/booking-views {agent, who?, place?}: someone opened the
     * page of an event booked on another website. From our website (agent: their browser; who:
     * BookingVisits::who(), as it asks for all its visitors and sends no address), or from the
     * app (place "app"; agent: the phone). The event's own admins aren't counted.
     */
    public function bookingView(Request $request, BookingVisits $visits, string $uid): JsonResponse
    {
        $data = $request->validate(['agent' => ['required', 'string', 'max:1000'], 'who' => ['required_unless:place,app', 'nullable', 'string', 'regex:/^[0-9a-f]{64}$/'], 'place' => ['nullable', Rule::in(EventBookingVisit::PLACES)]]);
        $viewer = $this->viewer($request);
        $event = PublicEvents::find($viewer, $uid);
        if (! $event) {
            return ApiResponse::notFound('Event not found.');
        }
        if (! $viewer || ! EventAccess::canManageEvent($viewer, $event)) {
            $visits->record($event, EventBookingVisit::VIEW, $data['place'] ?? EventBookingVisit::PLACES[0], $data['agent'], $data['who'] ?? BookingVisits::who((string) $request->ip(), $data['agent']));
        }

        return ApiResponse::success(null, 'OK');
    }

    /**
     * Venue and seating: the seat map, GET /api/event/v1/public/events/{uid}/seats.
     * Each zone (its gate, tickets, places left) and, numbered, its rows with the
     * seats taken or kept back; signed in, the viewer's own are under "mine".
     */
    public function seats(Request $request, string $uid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $event = PublicEvents::find($viewer, $uid);
        $seating = app(EventSeating::class);
        if (! $event || ! $seating->isOn($event)) {
            return ApiResponse::notFound('This event has no seat map.');
        }

        return ApiResponse::success($seating->map($event, $viewer ? (int) $viewer->getAuthIdentifier() : null), 'Seats.');
    }

    /** The website's session, else an app's Bearer token, else no one. */
    private function viewer(Request $request): ?Authenticatable
    {
        return $request->user() ?? (config('auth.guards.sanctum') ? $request->user('sanctum') : null);
    }

    /** How many are left, in words (PassesLeft::of). */
    private function passes(Event $event, ?Authenticatable $viewer): array
    {
        try {
            return PassesLeft::of($event, $viewer ? (int) $viewer->getAuthIdentifier() : null);
        } catch (\Throwable $e) {
            PageWarnings::once('passes', 'An event is shown without how many tickets are left', $e, ['event' => $event->uid]);

            return PassesLeft::unknown();
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function prices(Event $event): array
    {
        try {
            return EventPaidRegistrar::prices($event);
        } catch (\Throwable $e) {
            PageWarnings::once('prices', 'An event is shown without its prices', $e, ['event' => $event->uid]);

            return [];
        }
    }
}
