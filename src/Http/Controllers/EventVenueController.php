<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Services\EventVenues;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * Saved venues (pack Venue and seating), for the organisers (website only):
 * /events/manage/venues, the generic table event-venues with the form
 * event-venue; the options of the event form (venue, and each ticket's zone);
 * an event's seat map with who sits where.
 */
class EventVenueController extends Controller
{
    public function __construct(private EventVenues $venues, private EventSeating $seating) {}

    public function index(Request $request): View
    {
        return view('event::manage.venues', [
            'formId' => EventForms::VENUE,
            'table' => EventTables::ensureVenues(),
            'dataUrl' => route('events.manage.venues.data', [], false),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $query = $this->mine($request);
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('city', 'like', $like));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        $sorts = ['name' => 'name', 'city' => 'city', 'status_label' => 'status'];
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
            }
        }
        $rows = $query->orderBy('name')->skip($offset)->take($length)->get()->map(fn (EventVenue $v) => $this->venues->row($v))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->venues->row($this->find($request, $uid)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->venues->rules(EventAccess::manageableOrganisationIds($request->user())), $this->venues->messages());
        $venue = $this->venues->save(null, $data, (int) $request->user()->id);
        session()->flash('success', "{$venue->name} saved. Choose it for an event under Features (Venue and seating).");

        return response()->json(['success' => true, 'message' => 'Venue saved.', 'redirect_url' => route('events.manage.venues')], 201);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $venue = $this->find($request, $uid);
        $data = $request->validate($this->venues->rules(EventAccess::manageableOrganisationIds($request->user())), $this->venues->messages());

        return response()->json(['success' => true, 'message' => 'Venue saved.', 'data' => $this->venues->row($this->venues->save($venue, $data, (int) $request->user()->id))]);
    }

    /** The event form's "Seating: the venue": venues in use, of the organisations managed. */
    public function venueOptions(Request $request): JsonResponse
    {
        $venues = $this->mine($request)->where('status', EventVenue::STATUS_ACTIVE)->orderBy('name')->get();
        $several = $venues->pluck('organisation_id')->unique()->count() > 1;

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'No seating'],
            ...$venues->map(fn (EventVenue $v) => ['value' => (int) $v->id, 'label' => $v->name.($several ? ' ('.$v->organisation?->name.')' : '')])->all(),
        ]]);
    }

    /** Each ticket's "Zone (seating)": every zone of those venues, as "Venue: Zone". */
    public function zoneOptions(Request $request): JsonResponse
    {
        $venues = $this->mine($request)->where('status', EventVenue::STATUS_ACTIVE)->orderBy('name')->get();

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'Any zone'],
            ...$venues->flatMap(fn (EventVenue $v) => $v->zones->map(fn (EventVenueZone $z) => ['value' => $z->uid, 'label' => "{$v->name}: {$z->name}"]))->all(),
        ]]);
    }

    /** An event's seats: who sits where, and what is left. */
    public function seats(Request $request, string $uid): View
    {
        $event = Event::query()->with(['organisation:id,uid,name', 'seatingVenue'])->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event) && $this->seating->isOn($event), 404);

        return view('event::manage.seats', ['event' => $event, 'map' => $this->seating->map($event, null, names: true)]);
    }

    private function mine(Request $request)
    {
        return EventVenue::query()->with(['organisation:id,name', 'zones'])->whereIn('organisation_id', EventAccess::manageableOrganisationIds($request->user()));
    }

    private function find(Request $request, string $uid): EventVenue
    {
        return $this->mine($request)->where('uid', $uid)->firstOrFail();
    }
}
