<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Uid;

/**
 * Check-in at the entrance, for the organisers (website only; the app is for attendees).
 * The page opens the phone's camera and reads the pass's QR (the registration's code, as
 * the app and the website show it), or takes the code typed in. A confirmed registration
 * is checked in once; scanning it again says when it was. Undo puts it back.
 */
class EventCheckInController extends Controller
{
    public function show(Request $request, string $uid): View
    {
        $event = $this->find($request, $uid);

        return view('event::manage.check-in', [
            'event' => $event,
            'counts' => $this->counts($event),
        ]);
    }

    public function checkIn(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $registration = $this->registration($event, (string) $request->input('code'));
        if (! $registration instanceof EventRegistration) {
            return $this->answer($event, $registration, null, 422);
        }
        if ($registration->status !== EventRegistration::STATUS_REGISTERED) {
            return $this->answer($event, 'not_confirmed', $registration, 422);
        }
        if ($registration->checked_in_at) {
            return $this->answer($event, 'already', $registration);
        }
        $registration->forceFill(['checked_in_at' => now()])->save();

        return $this->answer($event, 'checked_in', $registration);
    }

    public function undo(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $registration = $this->registration($event, (string) $request->input('code'));
        if (! $registration instanceof EventRegistration) {
            return $this->answer($event, $registration, null, 422);
        }
        $registration->forceFill(['checked_in_at' => null])->save();

        return $this->answer($event, 'undone', $registration);
    }

    /** The registration a pass code belongs to, or why not: not_found | other_event. */
    private function registration(Event $event, string $code): EventRegistration|string
    {
        // The QR holds the code; a link to it (or spaces) is accepted too: its last part. A pass
        // from before the move to UUIDs (an old ULID, e.g. one saved on a phone) still works.
        $code = Uid::normalize(trim(basename(trim($code))));
        if (! Uid::isUuid($code)) {
            return 'not_found';
        }
        $registration = EventRegistration::query()->where('uid', $code)->first();
        if (! $registration) {
            return 'not_found';
        }

        return (int) $registration->event_id === (int) $event->id ? $registration->setRelation('event', $event) : 'other_event';
    }

    private function answer(Event $event, string $result, ?EventRegistration $registration, int $status = 200): JsonResponse
    {
        $message = match ($result) {
            'checked_in' => 'Checked in: '.$registration?->displayName().'.',
            'already' => 'Already checked in at '.LocalTime::at($registration?->checked_in_at)?->format(LocalTime::clock() === '24' ? 'H:i' : 'g:i A').'.',
            'undone' => 'Check-in undone for '.$registration?->displayName().'.',
            'not_confirmed' => match ($registration?->status) {
                EventRegistration::STATUS_AWAITING_PAYMENT => 'Not paid yet: '.$registration->displayName().' still has to pay.',
                EventRegistration::STATUS_UNDER_REVIEW => 'Payment still being checked for '.$registration->displayName().'.',
                default => 'This registration is cancelled.',
            },
            'other_event' => 'This pass is for another event.',
            default => 'No pass with this code.',
        };

        return response()->json([
            'success' => $status === 200,
            'result' => $result,
            'message' => $message,
            'registration' => $registration ? [
                'uid' => $registration->uid,
                'name' => $registration->displayName(),
                'people' => 1 + (int) $registration->guests,
                // Everyone on the pass (a paid registration lists them; a free one counts guests).
                'names' => is_array($registration->people) ? array_values(array_filter(array_map(fn ($p) => $p['name'] ?? null, $registration->people))) : [],
                'status_label' => $registration->statusLabel(),
                // Venue and seating: where they sit, and their entrance ("Stalls A12 (Gate 2)").
                'seats' => app(EventSeating::class)->labels($registration),
                'checked_in_at' => $registration->checked_in_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            ] : null,
            'counts' => $this->counts($event),
        ], $status);
    }

    /** @return array{checked_in: int, expected: int} people, guests included, of confirmed registrations */
    private function counts(Event $event): array
    {
        $confirmed = $event->registrations()->where('status', EventRegistration::STATUS_REGISTERED);

        return [
            'checked_in' => (int) (clone $confirmed)->whereNotNull('checked_in_at')->sum(DB::raw('1 + guests')),
            'expected' => (int) (clone $confirmed)->sum(DB::raw('1 + guests')),
        ];
    }

    /** Another organisation's event looks like a missing one. */
    private function find(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
