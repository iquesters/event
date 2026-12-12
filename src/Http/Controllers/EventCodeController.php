<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\EventCodes;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * A paid event's codes (free passes and money off): /events/manage/{uid}/codes,
 * the generic table event-codes with the forms event-code-add (a new one,
 * {uid} = the event) and event-code (change one, {uid} = the code).
 */
class EventCodeController extends Controller
{
    public function __construct(private EventCodes $codes) {}

    public function index(Request $request, string $uid): View
    {
        $event = $this->event($request, $uid);

        return view('event::manage.codes', [
            'event' => $event,
            'addFormId' => EventForms::CODE_ADD,
            'hasTickets' => $this->codes->tickets($event) !== [],
            'table' => EventTables::ensureCodes(),
            'dataUrl' => route('events.manage.codes.data', $event->uid, false),
        ]);
    }

    /** The table's rows. */
    public function data(Request $request, string $uid): JsonResponse
    {
        $query = $this->codes->of($this->event($request, $uid));
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('code', 'like', $like));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        $sorts = ['name' => 'name', 'code' => 'code', 'what_label' => 'value', 'used_label' => 'redemptions_count', 'until_label' => 'valid_until', 'status_label' => 'status'];
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
            }
        }
        $rows = $query->latest('id')->skip($offset)->take($length)->get()->map(fn (ProductDiscount $code) => $this->codes->row($code))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    /** One row (the table's record address: {data_url}/{code}), also the form's values. */
    public function record(Request $request, string $uid, string $code): JsonResponse
    {
        return ApiResponse::success($this->codes->row($this->codes->of($this->event($request, $uid))->where('uid', $code)->firstOrFail()));
    }

    /** The tickets a code can be for (the form's select). */
    public function tickets(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'Every ticket of this event'],
            ...array_map(fn ($t) => ['value' => (string) $t['product']->id, 'label' => $t['name']], $this->codes->tickets($event)),
        ]]);
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $data = $request->validate($this->codes->rules($event), $this->codes->messages());
        $code = $this->codes->create($event, $data, (int) $request->user()->id);
        session()->flash('success', "Code {$code->code} made. Send it to the people it is for: they type it when they register.");

        return response()->json(['success' => true, 'message' => 'Code made.', 'redirect_url' => route('events.manage.codes', $event->uid)]);
    }

    /** {uid} = the code. */
    public function update(Request $request, string $uid): JsonResponse
    {
        $code = ProductDiscount::query()->where('uid', $uid)->whereNotNull('code')->firstOrFail();
        $event = $this->codes->eventOf($code);
        abort_unless($event && EventAccess::canManageEvent($request->user(), $event), 404);
        $code = $this->codes->change($code, $request->validate($this->codes->rules($event, $code), $this->codes->messages()), (int) $request->user()->id);

        return response()->json(['success' => true, 'message' => 'Code saved.', 'data' => $this->codes->row($code)]);
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless($event->is_paid && EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
