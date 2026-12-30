<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Services\MealCounter;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * The crew of an event (EventCrew), on their phone:
 *   GET /events/crew/{uid}             their dashboard, the link in the invitation: a card for each duty
 *   GET /events/crew/{uid}/attendees   the small attendee list (duty "See attendees")
 * The link is no key: what opens it is signing in with the account that is in the crew. The
 * event's admins see the same pages. The other duties' pages have their own controllers.
 */
class CrewPageController extends Controller
{
    private const ICONS = [
        EventCrew::ATTENDEES => 'fa-users',
        EventCrew::CHECK_IN => 'fa-qrcode',
        EventCrew::FOOD => 'fa-utensils',
        EventCrew::AGENDA => 'fa-stopwatch',
        EventCrew::SCREEN => 'fa-display',
    ];

    public function __construct(private EventSchedule $schedule) {}

    public function show(Request $request, string $uid): View|Response
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        $user = $request->user();
        if (! EventAccess::canManageEvent($user, $event)) {
            if (! EventCrew::has($user, $event)) {
                return response()->view('event::crew.notice', ['text' => "This account isn't in the crew of this event. Sign in with the email or mobile number your invitation went to."], 403);
            }
            if (EventCrew::isOver($event)) {
                return response()->view('event::crew.notice', ['text' => 'This event is over.']);
            }
        }

        $cards = [];
        foreach (EventCrew::offered($event) as $duty => $label) {
            if (EventAccess::may($user, $event, $duty)) {
                $cards[] = ['label' => $label, 'icon' => self::ICONS[$duty]] + $this->card($event, $duty);
            }
        }

        return view('event::crew.event', ['event' => $event, 'cards' => $cards]);
    }

    public function attendees(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);

        return view('event::crew.attendees', [
            'event' => $event,
            'table' => EventTables::ensureCrewAttendees(),
            'dataUrl' => route('events.crew.attendees.data', $event->uid, false),
        ]);
    }

    /** The small list's rows. Never an email, a mobile, an amount, a note or a pass's code: they are not in the answer. */
    public function attendeesData(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $query = $event->registrations()->with(['user:id,name', 'mealCounts', 'dayChoices', 'persons.metas']);
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            // By the name shown: the one typed, else the account's.
            $query->where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere(fn ($n) => $n->where(fn ($e) => $e->whereNull('name')->orWhere('name', ''))->whereHas('user', fn ($u) => $u->where('name', 'like', $like))));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // Cancelled ones last; then newest first.
        $rows = $query->orderByRaw('case when status = ? then 1 else 0 end', [EventRegistration::STATUS_CANCELLED])->latest('id')
            ->skip($offset)->take($length)->get()->map(fn (EventRegistration $r) => $this->row($event, $r))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    private function row(Event $event, EventRegistration $registration): array
    {
        $registration->setRelation('event', $event);
        $people = 1 + (int) $registration->guests;
        $tickets = array_count_values(array_filter(array_column($registration->peopleList(), 'ticket')));

        return [
            // Not its uid: that is what the pass's QR holds.
            'uid' => (string) $registration->id,
            'name' => $registration->displayName() ?? '—',
            'people_label' => $people.' '.($people === 1 ? 'person' : 'people'),
            'status_label' => $registration->statusLabel(),
            'checked_in_label' => $registration->checked_in_at ? LocalTime::show($registration->checked_in_at, 'shorttime') : 'No',
            'tickets_label' => implode(', ', array_map(fn ($name, $n) => $n > 1 ? "{$name} × {$n}" : $name, array_keys($tickets), $tickets)),
            'seats_label' => implode(', ', app(EventSeating::class)->labels($registration)),
            'meals_label' => $registration->meals() === [] ? '' : EventMeals::countsInWords($registration->meals()),
            'days_label' => implode(', ', $this->schedule->chosenLabels($registration)),
        ];
    }

    /** What a duty's card says now, and where it goes. @return array{text: string, url: string} */
    private function card(Event $event, string $duty): array
    {
        return match ($duty) {
            EventCrew::ATTENDEES => [
                'text' => ($people = (int) $event->registrations()->whereIn('status', EventRegistration::ACTIVE_STATUSES)->sum(DB::raw('1 + guests'))).($people === 1 ? ' person' : ' people'),
                'url' => route('events.crew.attendees', $event->uid),
            ],
            EventCrew::CHECK_IN => [
                'text' => $this->checkedIn($event),
                'url' => route('events.manage.check-in', $event->uid),
            ],
            EventCrew::FOOD => [
                'text' => implode(', ', array_map(fn (array $kind) => "{$kind['label']} {$kind['given']} of {$kind['booked']} given", app(MealCounter::class)->totals($event))),
                'url' => route('events.crew.food', $event->uid),
            ],
            EventCrew::AGENDA => [
                'text' => $this->onNow($event),
                'url' => route('events.manage.agenda', $event->uid),
            ],
            EventCrew::SCREEN => [
                'text' => match ($waiting = app(EventScreens::class)->posts($event)->where('wall_status', EventScreens::WAITING)->count()) {
                    0 => 'No comments waiting',
                    1 => '1 comment waiting',
                    default => $waiting.' comments waiting',
                },
                'url' => route('events.manage.screen', $event->uid),
            ],
        };
    }

    /** "45 of 120 checked in", at the place the check-in page opens on. */
    private function checkedIn(Event $event): string
    {
        $place = $this->schedule->isOn($event) ? $this->schedule->doorPlace($event, $this->schedule->defaultDoorPlace($event)) : null;
        $counts = $this->schedule->doorCounts($event, $place);

        return "{$counts['checked_in']} of {$counts['expected']} checked in";
    }

    /** "Now: Keynote. Next: Tea" */
    private function onNow(Event $event): string
    {
        $agenda = $this->schedule->agenda($event);
        $said = array_filter([
            'Now: ' => $agenda->filter(fn (EventAgendaSession $s) => $s->state() === EventAgendaSession::NOW)->pluck('title')->implode(', '),
            'Next: ' => $agenda->first(fn (EventAgendaSession $s) => in_array($s->state(), [EventAgendaSession::SOON, EventAgendaSession::PLANNED], true))?->title,
        ]);

        return $said === [] ? 'Nothing on now' : implode('. ', array_map(fn ($when, $what) => $when.$what, array_keys($said), $said));
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::may($request->user(), $event, EventCrew::ATTENDEES), 404);

        return $event;
    }
}
