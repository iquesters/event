<?php

namespace Iquesters\Event\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\PublicEvents;
use Iquesters\Event\Support\RegistrationActions;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * "My events" for the apps (/api/event/v1/me/registrations): what the signed-in person
 * registered for, upcoming or past, each with its event (as a card), where the
 * registration stands, and the pass: the registration's code, shown as a QR, kept on the
 * phone so it opens without internet. A paid registration names its order (order_uid):
 * paying it is the payment module's API (/api/payment/v1/me/payments/{order_uid}).
 */
class MyRegistrationsApiController extends Controller
{
    public const PER_PAGE = 20;

    /** ?when=upcoming (default; soonest first) | past (latest first), ?page, ?per_page. */
    public function index(Request $request): JsonResponse
    {
        // Their bookings whose time ran out show as cancelled, even before the scheduled job runs.
        app(EventBooking::class)->expireDue(null, (int) $request->user()->getAuthIdentifier());
        $filters = $request->validate([
            'when' => ['nullable', 'in:upcoming,past'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $past = ($filters['when'] ?? 'upcoming') === 'past';
        // Over: ended, or (no end) its day is gone. Same rule as Event::isPast(). Not over is
        // written out (not NOT(over)): with no end, SQL's NOT(NULL …) would drop the row.
        $over = fn (Builder $q) => $q->where(fn ($q) => $q->where('ends_at', '<', now())
            ->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '<', now()->startOfDay())));
        $on = fn (Builder $q) => $q->where(fn ($q) => $q->where('ends_at', '>=', now())
            ->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())));

        $query = $this->mine($request)
            ->whereHas('event', $past ? $over : $on)
            // Upcoming: what's still on (a cancelled registration only in Past, as history).
            ->when(! $past, fn (Builder $q) => $q->whereIn('event_registrations.status', EventRegistration::ACTIVE_STATUSES))
            ->join('events', 'events.id', '=', 'event_registrations.event_id')
            ->select('event_registrations.*')
            ->orderBy('events.starts_at', $past ? 'desc' : 'asc')
            ->orderBy('event_registrations.id', 'desc');
        $page = $query->paginate((int) ($filters['per_page'] ?? self::PER_PAGE), ['*'], 'page', (int) ($filters['page'] ?? 1));

        return ApiResponse::paginated(
            $page->getCollection()->map(fn (EventRegistration $r) => $this->card($r))->all(),
            $page->total(), $page->perPage(), $page->currentPage(), 'My events.'
        );
    }

    /** One registration: the card, everyone in it, and the join link for those joining online (once confirmed). */
    public function show(Request $request, string $uid): JsonResponse
    {
        app(EventBooking::class)->expireDue(null, (int) $request->user()->getAuthIdentifier());
        $registration = $this->mine($request)->where('uid', $uid)->first();
        if (! $registration) {
            return ApiResponse::notFound('Registration not found.');
        }
        $event = $registration->event;
        $confirmed = $registration->status === EventRegistration::STATUS_REGISTERED;

        return ApiResponse::success($this->card($registration) + [
            'people' => $this->people($registration),
            'note' => $registration->note,
            'join_url' => $confirmed && $event->online_url && ($event->isOnline() || $registration->anyOnline()) ? $event->online_url : null,
            'maps_url' => $event->isOnline() ? null : $event->maps_url,
            'registered_at' => $registration->created_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            // Schedule: the days they chose ([]: every day) and the sessions they reserved seats at.
            'days' => app(EventSchedule::class)->chosenLabels($registration),
            'my_schedule' => app(EventSchedule::class)->mySchedule($registration),
            // What they may still do (the event page's buttons): /me/events/{event uid}/cancel|change|details|feedback.
            'actions' => RegistrationActions::for($request->user(), $registration->load('order')),
        ], 'Registration.');
    }

    /** The person's own registrations, of events still there (not deleted). */
    private function mine(Request $request): Builder
    {
        return EventRegistration::query()
            ->where('event_registrations.user_id', (int) $request->user()->getAuthIdentifier())
            ->whereHas('event')
            ->with(['event.organisation', 'order:id,uid']);
    }

    private function card(EventRegistration $registration): array
    {
        $event = $registration->event;
        $active = $registration->isActive();
        // The pass: only once confirmed (paid, if it's paid).
        $hasPass = $registration->status === EventRegistration::STATUS_REGISTERED && $event->status !== Event::STATUS_CANCELLED;

        return [
            'uid' => $registration->uid,
            'status' => $registration->status,
            'status_label' => $event->status === Event::STATUS_CANCELLED ? 'Event cancelled' : $registration->statusLabel(),
            'people_count' => 1 + (int) $registration->guests,
            'attend_label' => $registration->attendLabel(),
            'checked_in_at' => $registration->checked_in_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            // What its QR holds (the registration's uid).
            'pass_code' => $hasPass ? $registration->uid : null,
            // To show under the QR, as "K7M 4QX": typed in where scanning doesn't work.
            'short_code' => $hasPass ? $registration->shortCode() : null,
            // A paid registration: its order, to pay or see (payment API).
            'order_uid' => $registration->order?->uid,
            'to_pay' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT,
            // The time to book: payment details not sent by then, it's cancelled (null: no time).
            'pay_by' => $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT ? $registration->pay_by?->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            // Why it was cancelled, e.g. "Not paid in time" (null: not cancelled, or no reason kept).
            'cancel_reason' => $registration->status === EventRegistration::STATUS_CANCELLED ? $registration->cancel_reason : null,
            // For the attendee, when the reason has a friendlier word (e.g. not paid in time: "Time's up! …").
            'cancel_note' => $registration->status === EventRegistration::STATUS_CANCELLED ? EventBooking::cancelNote($registration->cancel_reason) : null,
            'event' => PublicEvents::card($event, $active ? [(int) $event->id => $registration->status] : []),
        ];
    }

    /**
     * Everyone in the registration: the registrant first, then guests (names, how
     * they come and, with seating, their seat and entrance).
     */
    private function people(EventRegistration $registration): array
    {
        $places = app(EventSeating::class)->placesOf($registration);
        $seat = fn (int $i) => isset($places[$i]) ? ['seat' => $places[$i]->label(), 'gate' => $places[$i]->zone->gate] : ['seat' => null, 'gate' => null];
        $people = $registration->peopleList();
        if ($people === []) {
            // A free registration: the registrant, then "Guest 1", "Guest 2"… when they have seats.
            return array_map(fn (int $i) => ['name' => $i === 0 ? $registration->displayName() : 'Guest '.$i, 'attend' => null] + $seat($i), array_keys([0 => 0] + $places));
        }
        $hybrid = $registration->event?->isHybrid();

        return array_map(fn (array $p, int $i) => [
            'name' => $p['name'] ?? null,
            'attend' => $hybrid ? EventRegistration::ATTEND_MODES[$registration->attendModeOf($p)] ?? null : null,
        ] + $seat($i), $people, array_keys($people));
    }
}
