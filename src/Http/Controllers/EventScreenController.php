<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Screens (feature pack):
 *   GET  /screen/{key}                  the screen for the hall (no sign-in; the key is the address)
 *   GET  /screen/{key}/data             what it shows now (the page asks every few seconds)
 *   GET  /events/manage/{uid}/screen    the page of the organisers and the crew with that duty: settings (form event-screen),
 *                                       the address, and the comments (generic table event-wall)
 *   PUT  /events/manage/screen/posts/{uid}  show or hide one comment (form event-wall-post)
 */
class EventScreenController extends Controller
{
    use Loggable;

    public function __construct(private EventScreens $screens) {}

    public function show(string $key): View
    {
        $event = $this->byKey($key);

        return view('event::screen.show', ['event' => $event, 'settings' => $this->screens->settings($event), 'dataUrl' => route('events.screen.data', $key)]);
    }

    public function data(string $key): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->screens->data($this->byKey($key))])
            ->header('Cache-Control', 'no-store');
    }

    public function manage(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);
        $manages = EventAccess::canManageEvent($request->user(), $event);

        return view('event::manage.screen', [
            'event' => $event,
            'formId' => EventForms::SCREEN,
            // Only the organisers may give the screen a new address.
            'formData' => $this->screens->formData($event) + ['manages' => $manages],
            'manages' => $manages,
            'screenUrl' => $this->screens->url($event),
            'table' => EventTables::ensureWall(),
            'dataUrl' => route('events.manage.screen.wall', $event->uid, false),
            'waiting' => $this->screens->posts($event)->where('wall_status', EventScreens::WAITING)->count(),
        ]);
    }

    public function save(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $data = $request->validate($this->screens->rules(), ['slides.*.title.required' => 'Give the slide a heading.']);
        $data['new_key'] = $request->boolean('new_key') && EventAccess::canManageEvent($request->user(), $event);
        $newAddress = $data['new_key'] && $event->screen_key;
        $this->screens->save($event, $data, (int) $request->user()->id);
        if ($newAddress) {
            session()->flash('success', 'Screen saved, with a new address: open the new one on the hall\'s screen.');
        }

        return response()->json(['success' => true, 'message' => 'Screen saved.', 'redirect_url' => $newAddress ? route('events.manage.screen', $event->uid) : null]);
    }

    /** The comments people agreed to show (the table's rows), waiting ones first. */
    public function wall(Request $request, string $uid): JsonResponse
    {
        $query = $this->screens->posts($this->event($request, $uid));
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // A column header sorts by what it shows; none chosen: waiting first, newest first.
        $sorts = ['wall_label' => 'wall_status', 'sent_at' => 'created_at'];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        if (! $sorted) {
            $query->orderByRaw('wall_status = ? desc', [EventScreens::WAITING]);
        }
        $rows = $query->latest('id')->skip($offset)->take($length)->get()
            ->map(fn (EventFeedbackResponse $r) => $this->screens->row($r))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    /** One comment (the table's record address, also the form's values). */
    public function wallRecord(Request $request, string $uid, string $post): JsonResponse
    {
        return ApiResponse::success($this->screens->row($this->screens->posts($this->event($request, $uid))->where('uid', $post)->firstOrFail()));
    }

    /** {uid} = the feedback: show it on the screen or hide it. */
    public function savePost(Request $request, string $uid): JsonResponse
    {
        $response = EventFeedbackResponse::query()->with(['event', 'user', 'matchedUser', 'metas', 'answers'])->where('uid', $uid)->where('wall', true)->firstOrFail();
        abort_unless($response->event && EventAccess::may($request->user(), $response->event, EventCrew::SCREEN) && $this->screens->isOn($response->event), 404);
        $data = $request->validate(['wall_status' => ['required', Rule::in([EventScreens::SHOWN, EventScreens::HIDDEN])]]);
        $this->screens->setStatus($response, $data['wall_status'], (int) $request->user()->id);

        return response()->json(['success' => true, 'message' => $data['wall_status'] === EventScreens::SHOWN ? 'On the screen.' : 'Hidden.', 'data' => $this->screens->row($response)]);
    }

    /** The screen of a published event with the pack ticked; anything else looks missing. */
    private function byKey(string $key): Event
    {
        $event = EventScreens::installed() ? Event::query()->with('organisation')->where('screen_key', $key)->first() : null;
        abort_unless($event && $event->status !== Event::STATUS_DRAFT && $this->screens->isOn($event), 404);

        return $event;
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::may($request->user(), $event, EventCrew::SCREEN) && $this->screens->isOn($event), 404);

        return $event;
    }
}
