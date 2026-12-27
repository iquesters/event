<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Services\BookingVisits;
use Iquesters\Event\Support\BookingLink;
use Iquesters\Event\Support\EventAccess;

/**
 * Events booked on another website (Support\BookingLink):
 *   GET  /e/{uid}/book                    count the click and open the event's booking link
 *   GET  /events/manage/options/booking   the event form's "How people book" (super admins)
 *   POST /events/manage/booking/preview   the event form's Review step: the link, to try it
 */
class BookingLinkController extends Controller
{
    /** Only ever the link saved on the event: never an address from the request. */
    public function open(Request $request, BookingVisits $visits, string $uid): RedirectResponse
    {
        $event = Event::query()->where('uid', $uid)->firstOrFail();
        $signed = $request->hasValidSignatureWhileIgnoring(['from'], false);
        abort_unless($event->isPublic() || EventAccess::canSee($request->user(), $event) || ($event->status !== Event::STATUS_DRAFT && $signed), 404);

        if (! $event->isBookedElsewhere() || $event->bookingClosedReason() !== null) {
            return redirect()->away(BookingLink::pageUrl($event));
        }
        if (! EventAccess::canManageEvent($request->user(), $event)) {
            $visits->fromRequest($event, EventBookingVisit::FORWARD, (string) $request->query('from'), $request, BookingLink::clickedBy($request, $signed));
        }

        return redirect()->away((string) $event->booking_url)->withHeaders(['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function options(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => BookingLink::options($request->user())]);
    }

    /** What a super admin has typed; for the organisation's admins the link saved on the event. */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        $url = $request->input('booking_url');
        if (! BookingLink::mayChoose($user)) {
            $event = Event::query()->where('uid', (string) $request->query('event'))->first();
            $url = $event && EventAccess::canManageEvent($user, $event) ? $event->booking_url : null;
        }
        $fits = is_string($url) && validator(['url' => $url], ['url' => ['required', 'max:500', 'url:https']])->passes();

        return response()->json(['success' => true, 'data' => ['html' => view('event::manage.booking-preview', ['url' => $fits ? $url : null])->render()]]);
    }
}
