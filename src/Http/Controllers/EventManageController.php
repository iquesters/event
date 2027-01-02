<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\EarlyBird;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Commerce\Support\PricePhase;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventVenues;
use Iquesters\Event\Support\BookingLink;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventCard;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventProducts;
use Iquesters\Event\Support\OrganisationInUse;
use Iquesters\Event\Support\EventRegistrationEditor;
use Iquesters\Event\Support\EventMessage;
use Iquesters\Event\Support\EventReminder;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\EventWords;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Support\MessageChannels;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Managing events (super-admins and organisation admins, each for their
 * organisations). The list is the generic table (event-manage-table, rows from
 * data()); the form is the event-details form schema, which posts JSON here.
 */
class EventManageController extends Controller
{
    use Loggable;

    public const TABLE = 'event-manage-table';

    public function __construct(private OrganisationContext $context, private EventPaidRegistrar $paid) {}

    /** The generic table (old address). */
    public function index(): RedirectResponse
    {
        $uid = DB::table('table_schemas')->where('slug', self::TABLE)->value('uid');
        abort_unless($uid, 404, 'Run event:seed to create the events table.');

        return redirect()->to(url("/list/{$uid}"));
    }

    /** One event in the table (old address). */
    public function edit(Request $request, string $uid): RedirectResponse
    {
        $event = $this->find($request, $uid);
        $table = DB::table('table_schemas')->where('slug', self::TABLE)->value('uid');
        $form = DB::table('form_schemas')->where('slug', EventForms::DETAILS)->value('uid');
        abort_unless($table && $form, 404);

        return redirect()->to(url("/list/{$table}/view/form/{$form}/data/{$event->uid}"));
    }

    /** The table's rows (data_url). */
    public function data(Request $request): JsonResponse
    {
        $query = Event::query()
            ->with(['organisation:id,uid,name', 'tickets'])
            ->withCount(['registrations as registered_count' => fn ($q) => $q->where('status', EventRegistration::STATUS_REGISTERED)])
            ->whereIn('organisation_id', $this->allowedIds($request))
            ->when(in_array($request->query('status'), Event::STATUSES, true), fn ($q) => $q->where('status', $request->query('status')));

        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('title', 'like', $like)->orWhere('venue', 'like', $like));
        }

        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();

        // Column (as the table names it) → what it sorts by; Shift-click sorts by several.
        $sorts = [
            'title' => 'events.title',
            'when' => 'events.starts_at', 'starts_at' => 'events.starts_at',
            'organisation' => Organisation::query()->select('name')->whereColumn('organisations.id', 'events.organisation_id'),
            'status_label' => 'events.status', 'status' => 'events.status',
            'registered' => 'registered_count',
            'created_at' => 'events.created_at',
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        // No column chosen: the event made last comes first.
        if (! $sorted) {
            $query->orderByDesc('events.created_at');
        }
        $query->orderByDesc('events.id');

        $rows = $query->skip($offset)->take($length)->get()->map(fn (Event $e) => $this->row($e, false))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid)->loadCount([
            'registrations as registered_count' => fn ($q) => $q->where('status', EventRegistration::STATUS_REGISTERED),
        ]);
        $row = $this->row($event);

        return ApiResponse::success($row + EventCard::details($event, $row['agenda']));
    }

    /** A part of the component event.details: the menus to the event's other pages. */
    public function links(Request $request, string $uid): View
    {
        return view('event::manage.links', ['event' => $this->find($request, $uid)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request, null);
        [$data, $paid] = $this->splitPaid($validated, null);
        $data['features'] = EventFeatures::fromInput($request->input('features', []));
        [$data['venue_id'], $data['venue_arrangement'], $validated['tickets']] = $this->seating($data, $validated['tickets'] ?? [], null);
        OrganisationInUse::checkPublishing($this->columns($data) + $paid);
        $event = Event::create($this->columns($data) + $paid + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->saveCover($event, $request);
        $this->saveAgenda($event, $validated['agenda'], (int) $request->user()->id);
        $this->afterSave($event, (int) $request->user()->id, $validated['tickets'] ?? []);
        EventActivity::eventCreated($event, (int) $request->user()->id);
        static::logInfo('Event created', ['event' => $event->uid, 'user_id' => $request->user()->id]);

        return response()->json(['success' => true, 'message' => $event->status === Event::STATUS_PUBLISHED ? 'Event published.' : 'Event saved.', 'data' => $this->row($event)], 201);
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $validated = $this->validated($request, $event);
        [$data, $paid] = $this->splitPaid($validated, $event);
        $data['features'] = EventFeatures::fromInput($request->input('features', []), $event);
        [$data['venue_id'], $data['venue_arrangement'], $validated['tickets']] = $this->seating($data, $validated['tickets'] ?? [], $event);
        // As it was, for the activity log (its tickets read now, before they are saved).
        $old = clone $event;
        EventProducts::ticketRows($old);
        $columns = $this->columns($data) + $paid + ['updated_by' => $request->user()->id];
        OrganisationInUse::checkPublishing($columns, $event);
        $moves = ($columns['booking_mode'] ?? null) === Event::BOOKING_EXTERNAL && ! $event->isBookedElsewhere();
        if ($moves) {
            // Bookings whose time ran out are cancelled first, on their own: they stay cancelled if the save is refused.
            app(EventBooking::class)->expireDue($event);
        }
        DB::transaction(function () use ($request, $event, $old, $columns, $moves, $validated) {
            // Checked again, now that nobody else can change the agenda: refused, nothing is saved.
            if ($validated['agenda'] !== null) {
                app(EventSchedule::class)->holdAgenda($event, $validated['agenda_token'] ?? null);
            }
            // Booking moves to another website: not once people have registered here (nobody can meanwhile).
            if ($moves) {
                Event::query()->whereKey($event->id)->lockForUpdate()->first();
                BookingLink::refuseWithRegistrations($event);
            }
            $event->update($columns);
            // Moved to another date: its days and sessions go with it.
            app(EventSchedule::class)->moveWith($event, $old);
            $this->saveAgenda($event, $validated['agenda'], (int) $request->user()->id, $old);
        });
        $changed = array_keys($event->getChanges());
        $this->saveCover($event, $request);
        $this->afterSave($event, (int) $request->user()->id, $validated['tickets'] ?? []);
        if ($event->cover_image !== $old->cover_image) {
            $changed[] = 'cover_image';
        }
        EventActivity::eventChanged($event, $old, $changed, (int) $request->user()->id);
        static::logInfo('Event changed', ['event' => $event->uid, 'fields' => $changed, 'by' => $request->user()->id]);
        $this->fireChange($event, $old);

        return response()->json(['success' => true, 'message' => 'Event saved.', 'data' => $this->row($event->fresh('organisation'))]);
    }

    /** Cancelled, or moved to another date or place: only an event people could see and that isn't over. */
    private function fireChange(Event $event, Event $old): void
    {
        if ($old->status !== Event::STATUS_PUBLISHED || $old->isPast()) {
            return;
        }
        if ($event->status === Event::STATUS_CANCELLED) {
            Hook::fire('event.cancelled', $event);

            return;
        }
        // Its new date gets a reminder of its own, where that is still to come.
        if (! $event->localStart()->equalTo($old->localStart())
            && $event->starts_at->gt(now()->addHours((int) ConfProvider::from(Module::EVENT)->reminder_hours))) {
            $event->removeMeta(Event::META_REMINDED_AT);
        }
        // Not for a space or a capital letter in the address.
        $place = fn (Event $e) => Str::lower(Str::squish($e->place()));
        if ($event->status === Event::STATUS_PUBLISHED && ! $event->isPast()
            && (! $event->localStart()->equalTo($old->localStart()) || $place($event) !== $place($old))) {
            Hook::fire('event.moved', $event, ['old' => $old->only(['starts_at', 'times_utc', 'location_type', 'venue', 'address'])]);
        }
    }

    /** Options of the event form's selects. */
    public function organisationOptions(Request $request): JsonResponse
    {
        $organisations = Organisation::query()->whereIn('id', EventAccess::manageableOrganisationIds($request->user()))->orderBy('name')->get(['id', 'name']);

        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => 'Choose…'],
            ...$organisations->map(fn ($o) => ['value' => (int) $o->id, 'label' => $o->name])->all(),
        ]]);
    }

    public function typeOptions(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            ['value' => '', 'label' => '—'],
            ...array_map(fn ($t) => ['value' => $t, 'label' => $t], ConfProvider::from(Module::EVENT)->types()),
        ]]);
    }

    public function attendees(Request $request, string $uid): View
    {
        $event = $this->find($request, $uid);
        $registrations = $event->registrations()->with(['mealCounts', 'user:id,name,email', 'order:id,uid,reference,total,discount_total,discount_code,currency,status,payment_started_at'])->orderBy('created_at')->get();
        $active = $registrations->filter->isActive();
        $confirmed = $registrations->where('status', EventRegistration::STATUS_REGISTERED);
        $count = fn ($rows, string $field) => $event->is_paid ? (int) $rows->sum($field) : null;
        $meals = EventMeals::shown($event) || $confirmed->contains(fn ($r) => EventMeals::shown($event, $r));
        $totals = [
            'registrations' => $active->count(),
            'people' => $active->count() + (int) $active->sum('guests'),
            'confirmed_people' => $confirmed->count() + (int) $confirmed->sum('guests'),
            'adults' => $count($confirmed, 'adults'),
            'children' => $count($confirmed, 'children'),
            // How many of each kind of meal: [key => count].
            'meals' => $meals ? EventMeals::totals($confirmed) : null,
            'paid' => $event->is_paid ? (float) $confirmed->sum(fn ($r) => (float) $r->order?->total) : null,
            // In person and online: how many of the confirmed people come each way.
            'online_people' => $event->isHybrid() ? (int) $confirmed->sum(fn ($r) => $r->setRelation('event', $event)->onlineCount()) : null,
        ];
        if ($totals['online_people'] !== null) {
            $totals['in_person_people'] = $totals['confirmed_people'] - $totals['online_people'];
        }

        return view('event::manage.attendees', [
            'event' => $event,
            'registrations' => $registrations,
            // The list: the generic table (form schemas and record sections), this event's rows.
            'table' => EventTables::ensureAttendees(),
            'dataUrl' => route('events.manage.attendees.data', $event->uid, false),
            'totals' => $totals,
            'addFormId' => $event->is_paid ? EventForms::addAttendeeSlug($event) : null,
            'payRoute' => Route::has('payment.pay'),
            // The button for the reminder to everyone registered.
            'reminder' => EventReminder::possible($event) ? [
                'count' => EventReminder::count($event),
                'channels' => EventReminder::channels($event),
                'waits_for_queue' => EventReminder::waitsForQueue(),
                'last' => EventReminder::last($event),
            ] : null,
            // The button for a message the organiser writes.
            'message' => EventMessage::possible($event) ? [
                'open' => EventMessage::open($event),
                'waits_for_queue' => MessageChannels::waitForQueue(EventMessage::MESSAGE),
                'last' => EventMessage::last($event),
            ] : null,
        ]);
    }

    /** The button "Send reminder" of the Attendees page (form schema event-send-reminder). */
    public function sendReminder(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $data = $request->validate(['last' => 'nullable|string|max:30']);
        if (! EventReminder::possible($event) || ! EventReminder::channels($event)) {
            return response()->json(['success' => false, 'message' => 'The reminder was not sent: it is switched off, or nobody can get it now.'], 422);
        }
        $count = EventReminder::count($event);
        if (! EventReminder::send($event, $data['last'] ?? null, (int) $request->user()->id)) {
            return response()->json(['success' => false, 'message' => 'The reminder was already sent a moment ago. It was not sent again.'], 422);
        }
        static::logInfo('Reminder sent', ['event' => $event->uid, 'registrations' => $count, 'by' => $request->user()->id]);
        $message = 'The reminder is on its way to '.$count.' '.Str::plural('registration', $count).'.';
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.manage.attendees', $event->uid)]);
    }

    /** The add-attendee form (event-add-attendee-{uid}) posts here: crew, invited guests, people paying at the desk. */
    public function addAttendee(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        abort_unless($event->is_paid, 404);
        $data = $request->validate(EventPaidRegistrar::rules($event, true), EventPaidRegistrar::messages($event));

        try {
            $registration = $this->paid->register($event, $data, $request->user(), ['admin' => true, 'by' => (int) $request->user()->id]);
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors], 422);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $order = $registration->order;
        $message = $order?->isPaid()
            ? 'Added: '.$registration->displayName().' (free).'
            : 'Added: '.$registration->displayName().'. Order '.$order?->reference.' waits for payment (Payments → Record a payment, or send them the pay link).';
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.manage.attendees', $event->uid)]);
    }

    /** One registration: everyone in it, its order, and Cancel. */
    /** The Attendees table's rows (generic table, data_url): this event's registrations. */
    public function attendeesData(Request $request, string $uid): JsonResponse
    {
        $event = $this->find($request, $uid);
        $query = $event->registrations()->with(['user:id,name,email', 'order:id,uid,reference,total,discount_total,discount_code,currency,status,payment_started_at']);
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)
                ->orWhereHas('order', fn ($o) => $o->where('reference', 'like', $like))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();

        // A column header sorts by what the column shows (the real value, not its label).
        $users = (new (UserModel::name()))->getTable();
        $order = fn (string $column) => Order::query()->select($column)->whereColumn('orders.id', 'event_registrations.order_id');
        $sorts = [
            'name' => DB::raw("coalesce(nullif(event_registrations.name, ''), (select {$users}.name from {$users} where {$users}.id = event_registrations.user_id))"),
            'reference' => $order('reference'),
            'people_label' => DB::raw('1 + coalesce(event_registrations.guests, 0)'),
            'total_label' => $order('total'),
            'status_label' => 'event_registrations.status',
            'registered_at' => 'event_registrations.created_at',
        ];
        $sorted = false;
        foreach (array_filter(explode(',', (string) $request->query('sort', ''))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
                $sorted = true;
            }
        }
        if ($sorted) {
            $query->orderByDesc('event_registrations.id');
        } else {
            // Active first (waiting for payment, being checked, confirmed), then cancelled; newest first.
            $query->orderByRaw('case when event_registrations.status = ? then 1 else 0 end', [EventRegistration::STATUS_CANCELLED])->latest('event_registrations.id');
        }
        $rows = $query->with(['dayChoices', 'mealCounts'])->skip($offset)->take($length)->get()->map(fn (EventRegistration $r) => $this->attendeeRow($event, $r))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    /** One row of the Attendees table (the table's record address: {data_url}/{registration}). */
    public function attendeeRecord(Request $request, string $uid, string $registration): JsonResponse
    {
        $event = $this->find($request, $uid);
        $row = $event->registrations()->with(['user:id,name,email', 'order:id,uid,reference,total,discount_total,discount_code,currency,status,payment_started_at'])->where('uid', $registration)->firstOrFail();

        return ApiResponse::success($this->attendeeRow($event, $row));
    }

    /** The registration in the Attendees side panel (record section): people, tickets, the order. */
    public function registrationSummary(Request $request, string $uid): View
    {
        $registration = EventRegistration::query()->with(['event', 'order', 'user:id,name,email'])->where('uid', $uid)->firstOrFail();
        $event = $this->find($request, $registration->event->uid);

        return view('event::manage.partials.registration-card', [
            'event' => $event,
            'registration' => $registration,
            'payUrl' => $registration->order && ! $registration->order->isPaid() && Route::has('payment.pay')
                ? route('payment.pay', $registration->order->uid) : null,
            'recordPaymentUrl' => self::recordPaymentUrl($request, $registration),
        ]);
    }

    /**
     * Payment's "Record a payment" for the registration's order, filled in, for who manages its
     * payments: the person paid the organisers directly. None once details were sent (they wait
     * in Payments), it is paid or cancelled, or with a payment module without that page.
     */
    private static function recordPaymentUrl(Request $request, EventRegistration $registration): ?string
    {
        $order = $registration->order;
        if (! $order || ! Route::has('payment.orders.record')
            || ! in_array($order->status, [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED], true)
            || ! \Iquesters\Payment\Support\PaymentAccess::canManage($request->user(), $order)) {
            return null;
        }

        return route('payment.orders.record', ['uid' => $order->uid, 'return' => route('events.manage.registrations.show', $registration->uid, false)]);
    }

    private const STATUS_TONES = [
        EventRegistration::STATUS_REGISTERED => 'success',
        EventRegistration::STATUS_UNDER_REVIEW => 'info',
        EventRegistration::STATUS_AWAITING_PAYMENT => 'warning',
        EventRegistration::STATUS_CANCELLED => 'secondary',
    ];

    private function attendeeRow(Event $event, EventRegistration $r): array
    {
        $order = $r->order;
        $people = 1 + (int) $r->guests;
        $money = fn ($v) => '₹'.rtrim(rtrim(number_format((float) $v, 2), '0'), '.');

        return [
            'uid' => $r->uid,
            'name' => $r->displayName() ?? '—',
            'contact' => trim(($r->email ?: $r->user?->email ?: '').($r->phone ? ' · '.$r->phone : ''), ' ·'),
            'reference' => $order?->reference,
            'people' => $people,
            'people_label' => $people.' '.($people === 1 ? 'person' : 'people').($r->children ? ' ('.$r->children.' '.($r->children === 1 ? 'child' : 'children').')' : ''),
            // Meals only when someone comes in person, and the event has food.
            'meals' => EventMeals::shown($event, $r) && $r->setRelation('event', $event)->onlineCount() < $people ? EventMeals::countsInWords($r->meals()) : null,
            // In person and online: "In person", "Online" or "2 in person · 1 online".
            'attend_label' => $r->attendLabel(),
            // The days they chose, when the event asks ("Day 1, Day 3"); none: every day.
            'days_label' => $r->dayIds() !== null ? (implode(', ', app(EventSchedule::class)->chosenLabels($r)) ?: null) : null,
            'total_label' => $order ? $money($order->total) : null,
            'donation_label' => (float) $r->donation > 0 ? 'Donation '.$money($r->donation) : null,
            // A free pass, or money off.
            'code_label' => $order?->discount_code ? ($order->isComplimentary() ? 'Free pass' : 'Code').' '.$order->discount_code : null,
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'status_tone' => self::STATUS_TONES[$r->status] ?? 'secondary',
            'added_by_admin' => $r->source === 'admin' ? 'Added by admin' : null,
            'registered_at' => (LocalTime::show($r->created_at, 'shorttime') ?: null),
            'can_cancel' => $r->isActive() && ! ($order?->isPaid() && (float) $order->total > 0) ? '1' : '0',
            // Gone on to pay but no payment details sent: an admin may unlock it for changes.
            'can_unlock' => $r->isActive() && $order && $order->status === Order::STATUS_AWAITING_PAYMENT && $order->paymentStarted() ? '1' : '0',
        ];
    }

    public function registration(Request $request, string $uid): View
    {
        $registration = EventRegistration::query()->with(['event', 'order', 'user:id,name,email'])->where('uid', $uid)->firstOrFail();
        $event = $this->find($request, $registration->event->uid);

        return view('event::manage.registration', [
            'event' => $event,
            'registration' => $registration,
            'editFormId' => EventRegistrationEditor::mayEdit($request->user(), $registration, true) ? EventRegistrationEditor::adminSlug($event) : null,
            'editFormData' => $registration->hasPeople() ? EventRegistrationEditor::formData($registration) : null,
            'canCancel' => $registration->isActive() && ! ($registration->order?->isPaid() && (float) $registration->order->total > 0),
            // Gone on to pay, no payment details sent: an admin can let them change it again.
            'unlockFormId' => $registration->isActive() && $registration->order && ! $registration->order->isChangeable()
                && $registration->order->status === Order::STATUS_AWAITING_PAYMENT ? EventForms::UNLOCK_REGISTRATION : null,
            'payUrl' => $registration->order && ! $registration->order->isPaid() && Route::has('payment.pay')
                ? route('payment.pay', $registration->order->uid) : null,
            'recordPaymentUrl' => self::recordPaymentUrl($request, $registration),
        ]);
    }

    /** Cancel a registration that isn't paid (its order is cancelled too); form event-registration-admin-cancel, {uid} = the registration. */
    /** An admin corrects a registration's details (form schema event-registration-admin-edit-{event uid}; {uid} = the registration). */
    public function updateRegistration(Request $request, string $uid): JsonResponse
    {
        $registration = EventRegistration::query()->with(['event', 'order.lines'])->where('uid', $uid)->firstOrFail();
        $event = $this->find($request, $registration->event->uid);
        if (! EventRegistrationEditor::mayEdit($request->user(), $registration, true)) {
            return response()->json(['success' => false, 'message' => 'This registration can no longer be changed (cancelled, or a free registration).'], 422);
        }
        app(EventRegistrationEditor::class)->update($registration, $request->all(), $request->user(), true);
        $message = 'Details of '.$registration->fresh()->displayName().' saved.';
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.manage.registrations.show', $registration->uid)]);
    }

    /** The registrant went on to pay but hasn't sent payment details: let them change who comes again. */
    public function unlockRegistration(Request $request, string $uid): JsonResponse
    {
        $registration = EventRegistration::query()->with(['event', 'order'])->where('uid', $uid)->firstOrFail();
        $this->find($request, $registration->event->uid);
        if (! $registration->order || ! $registration->isActive()) {
            return response()->json(['success' => false, 'message' => 'This registration has no order to unlock.'], 422);
        }
        try {
            app(OrderService::class)->unlockPayment($registration->order, (int) $request->user()->id);
        } catch (OrderException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        $registration->recordEdit(['Unlocked: the registrant can change who comes again before paying.'], (int) $request->user()->id, $request->user()->name, true);
        ActivityLog::record('event.registration_unlocked', $registration, ['event' => $registration->event->uid], (int) $registration->event->organisation_id);
        static::logInfo('Registration unlocked', ['event' => $registration->event->uid, 'registration' => $registration->uid, 'by' => $request->user()->id]);
        $message = 'Unlocked: '.$registration->displayName().' can change the registration again before paying.';
        session()->flash('success', $message);
        // Back where the admin was: the Attendees list (side panel) or the registration's page.
        $back = str_contains(url()->previous(), '/registrations/') ? route('events.manage.registrations.show', $registration->uid) : route('events.manage.attendees', $registration->event->uid);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => $back]);
    }

    public function cancelRegistration(Request $request, string $uid): JsonResponse
    {
        $registration = EventRegistration::query()->with(['event', 'order'])->where('uid', $uid)->firstOrFail();
        $event = $this->find($request, $registration->event->uid);

        try {
            if ($event->is_paid && $registration->order_id) {
                $this->paid->cancel($registration, (int) $request->user()->id, 'Cancelled by an admin', true);
            } else {
                $registration->update(['status' => EventRegistration::STATUS_CANCELLED]);
                // Cancelled already: nothing happened.
                if ($registration->wasChanged('status')) {
                    EventActivity::cancelled($registration, $event, EventActivity::BY_ORGANISER, (int) $request->user()->id);
                    static::logInfo('Registration cancelled', ['event' => $event->uid, 'registration' => $registration->uid, 'by' => $request->user()->id]);
                    Hook::fire('event.registration.cancelled', $registration, ['by' => 'organiser']);
                }
            }
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $message = 'Registration of '.$registration->displayName().' cancelled.';
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('events.manage.attendees', $event->uid)]);
    }

    public function export(Request $request, string $uid): StreamedResponse
    {
        $event = $this->find($request, $uid);
        $registrations = $event->registrations()->with(['user:id,name,email', 'order:id,reference,total,discount_code,status', 'persons.metas', 'dayChoices', 'mealCounts'])
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)->orderBy('created_at')->get();

        // Days and sessions: which days each one comes (when the event asks).
        $schedule = app(EventSchedule::class);
        $withDays = $schedule->asksDays($event);
        $days = fn (EventRegistration $r) => $r->dayIds() !== null ? implode(', ', $schedule->chosenLabels($r)) : 'Every day';

        // Paid: one row per person; free: one per registration.
        $rows = $event->is_paid ? (int) $registrations->sum(fn (EventRegistration $r) => $r->persons->count()) : $registrations->count();
        ActivityLog::record('event.list_downloaded', $event, ['list' => 'Attendees', 'rows' => $rows, 'registrations' => $registrations->count()]);
        static::logInfo('Attendee list downloaded', ['event' => $event->uid, 'rows' => $rows, 'by' => $request->user()->id]);

        return response()->streamDownload(function () use ($event, $registrations, $withDays, $days) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel opens it as UTF-8
            if (! $event->is_paid) {
                $withMeals = $registrations->contains(fn ($r) => EventMeals::shown($event, $r));
                $kinds = $withMeals ? array_map('strval', array_keys(EventMeals::totals($registrations))) : [];
                fputcsv($out, array_merge(['Name', 'Email', 'Guests', 'Note', 'Status', 'Registered at'], array_map(fn ($kind) => 'Meals: '.EventRegistration::mealLabel($kind), $kinds), $withDays ? ['Days'] : []), ',', '"', '');
                foreach ($registrations as $registration) {
                    fputcsv($out, array_merge([
                        $registration->displayName(),
                        $registration->email ?: $registration->user?->email,
                        $registration->guests,
                        $registration->note,
                        $registration->statusLabel(),
                        LocalTime::format($registration->created_at, 'Y-m-d H:i'),
                    ], array_map(fn ($kind) => $registration->meals()[$kind] ?? 0, $kinds), $withDays ? [$days($registration)] : []), ',', '"', '');
                }
                fclose($out);

                return;
            }

            // Paid: one row per person (the caterer's and the desk's list).
            fputcsv($out, array_merge(['Reference', 'Status', 'Person', 'Registrant / guest', 'Relation', 'Attending', 'Gender', 'Age', EventWords::t('Ticket'), 'Meal', 'With membership', 'Email', 'Mobile', 'Registered by', 'Order total', 'Registered at', 'Code'], $withDays ? ['Days'] : []), ',', '"', '');
            foreach ($registrations as $registration) {
                foreach ($registration->peopleList() as $person) {
                    fputcsv($out, array_merge([
                        $registration->order?->reference,
                        $registration->statusLabel(),
                        $person['name'] ?? '',
                        ($person['role'] ?? '') === 'registrant' ? 'Registrant' : 'Guest',
                        EventRegistration::relationLabel($person['relation'] ?? null),
                        // Each person's own way.
                        $event->isHybrid() ? EventRegistration::ATTEND_MODES[$registration->setRelation('event', $event)->attendModeOf((array) $person)] : '',
                        EventRegistration::genderLabel($person['gender'] ?? null),
                        ($person['age_group'] ?? 'adult') === 'child' ? 'Child' : 'Adult',
                        $person['ticket'] ?? '',
                        EventRegistration::mealLabel($person['meal'] ?? null),
                        ! empty($person['with_membership']) ? 'Yes' : '',
                        $person['email'] ?? '',
                        $person['phone'] ?? '',
                        $registration->displayName(),
                        $registration->order?->total,
                        LocalTime::format($registration->created_at, 'Y-m-d H:i'),
                        $registration->order?->discount_code,
                    ], $withDays ? [$days($registration)] : []), ',', '"', '');
                }
            }
            fclose($out);
        }, $event->slug.'-attendees.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Feedback on: start from the event type's questions; keep the attendee form in step. */
    /** A new cover replaces the old one; "remove" deletes it. Kept on the public disk. */
    private function saveCover(Event $event, Request $request): void
    {
        $file = $request->file('cover_image');
        if (! $file && ! $request->boolean('remove_cover')) {
            return;
        }
        if ($event->cover_image) {
            Storage::disk('public')->delete($event->cover_image);
        }
        $event->forceFill(['cover_image' => $file ? $file->store('events/'.$event->uid, 'public') : null])->saveQuietly();
    }

    /** Agenda: its days follow its dates, then its items ($rows null: none sent, they stay as they are). */
    private function saveAgenda(Event $event, ?array $rows, int $by, ?Event $old = null): void
    {
        $schedule = app(EventSchedule::class);
        $schedule->syncDays($event);
        if ($rows !== null) {
            $schedule->saveAgenda($event, $rows, $by, $old);
        }
    }

    private function afterSave(Event $event, ?int $by = null, array $tickets = []): void
    {
        // Paid: its tickets as commerce products. Free: off sale.
        if ($event->is_paid) {
            EventProducts::sync($event, $tickets, $by);
            EventMeals::sync($event, $by);
            // Asks for a donation: the organisation needs a donation product (made once, then reused).
            if ($event->paid('ask_donation')) {
                EventProducts::ensureDonation($event, $by);
            }
        } elseif ($event->tickets()->exists()) {
            EventProducts::stopSelling($event);
            EventMeals::sync($event, $by);
        }

        if ($event->feedback_enabled) {
            FeedbackPresets::apply($event); // only when it has no feedback form yet
        }
    }

    private function row(Event $event, bool $agenda = true): array
    {
        return [
            'uid' => $event->uid,
            'organisation_id' => $event->organisation_id,
            'organisation' => $event->organisation?->name,
            'title' => $event->title,
            'type' => $event->type,
            'description' => $event->description,
            // Stored in UTC; the form shows them in the organiser's own time zone.
            'starts_at' => $event->inputTime('starts_at'),
            'ends_at' => $event->inputTime('ends_at'),
            'when' => $event->starts_at ? $event->localStart()->format(LocalTime::style('datetime')) : null,
            'location_type' => $event->location_type ?: Event::LOCATION_IN_PERSON,
            'theme' => $event->color(),
            'maps_url' => $event->maps_url,
            // "Remove the current cover image" shows only when there is one.
            'has_cover' => (bool) $event->cover_image,
            'remove_cover' => false,
            'venue' => $event->venue,
            'address' => $event->address,
            'city' => $event->city,
            'online_url' => $event->online_url,
            'visibility' => $event->visibility,
            'status' => $event->status,
            'status_label' => $event->statusLabel(),
            ...EventCard::row($event),
            'features' => EventFeatures::of($event),
            'venue_id' => $event->venue_id,
            'venue_arrangement' => $event->venue_arrangement,
            // The Agenda step's rows, and the agenda as it is now (changed meanwhile, the save is refused). Also
            // with Agenda off: it may be ticked in this form. Not in the list.
            ...($agenda ? [
                'agenda' => app(EventSchedule::class)->agendaRows($event),
                'agenda_token' => app(EventSchedule::class)->agendaToken($event),
            ] : []),
            'registration_open' => $event->registration_open,
            'capacity' => $event->capacity,
            'registration_opens_at' => $event->inputTime('registration_opens_at'),
            'registration_closes_at' => $event->inputTime('registration_closes_at'),
            'feedback_enabled' => $event->feedback_enabled,
            'registered' => ($event->registered_count ?? 0).($event->capacity ? ' / '.$event->capacity : ''),
            'limit_places' => $event->capacity !== null,
            ...BookingLink::row($event, auth()->user()),
            'is_paid' => (bool) $event->is_paid,
            // The ticket rows of the form (their products' current prices).
            'child_age' => $event->paid('child_age'),
            'ask_donation' => (bool) $event->paid('ask_donation', false),
            'with_membership' => (bool) $event->paid('with_membership', false),
            ...EventMeals::settingsRow($event),
            'tickets' => collect(EventProducts::ticketRows($event))->map(fn ($t) => [
                'product_id' => $t['product_id'] ?? null,
                'name' => $t['name'] ?? '',
                'price' => $t['price'] ?? 0,
                'limit' => $t['limit'] ?? null,
                'includes' => $t['includes'] ?? null,
                'for' => $t['for'] ?? 'everyone',
                'attend' => $t['attend'] ?? 'both',
                'admin_only' => (bool) ($t['admin_only'] ?? false),
                ...EarlyBird::toInput(PricePhase::fromArray($t['early'] ?? null)),
                'zone' => $t['zone'] ?? null,
            ])->values()->all(),
        ];
    }

    private function validated(Request $request, ?Event $event): array
    {
        $conf = ConfProvider::from(Module::EVENT);
        $publicAllowed = (bool) $conf->public_events;
        $this->fromSavedVenue($request);
        // Booked on another website: features, places, tickets, food, feedback and the link to join online are not ours (the form hides them, whatever they still hold).
        $elsewhere = BookingLink::modeAfter($request, $event) === Event::BOOKING_EXTERNAL;
        if ($elsewhere) {
            $request->merge([
                'features' => [], 'online_url' => null, 'venue_arrangement' => null, 'limit_places' => false, 'capacity' => null, 'is_paid' => false, 'tickets' => [],
                'with_membership' => false, 'ask_donation' => false, 'meal_mode' => EventMeals::OFF, 'feedback_enabled' => false, 'feedback_anonymous' => false,
            ]);
        }

        // The Agenda step: only with Agenda ticked. Sent without it (an older form), the agenda stays as it is;
        // in a form with a cover image, a step without rows sends only its token.
        $agenda = ! $elsewhere && in_array(EventFeatures::SCHEDULE, EventFeatures::fromInput($request->input('features', []), $event), true);
        $sent = $agenda && ($request->has('agenda') || $request->filled('agenda_token'));

        $data = $request->validate([
            'organisation_id' => ['required', 'integer', Rule::in(EventAccess::manageableOrganisationIds($request->user()))],
            'title' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:10000'],
            'location_type' => ['nullable', Rule::in(Event::LOCATIONS)],
            'starts_at' => ['required', 'date'],
            'ends_at' => [$conf->require_end_time ?? false ? 'required' : 'nullable', 'date', 'after_or_equal:starts_at'],
            // In person needs the venue; online needs the link (booked on another website: they send it).
            'venue' => ['nullable', 'string', 'max:255', 'required_unless:location_type,online'],
            'address' => ['nullable', 'string', 'max:1000'],
            'city' => ['nullable', 'string', 'max:100'],
            'online_url' => ['nullable', 'url:http,https', 'max:255', ...($elsewhere ? [] : ['required_if:location_type,online,hybrid'])],
            'visibility' => ['required', Rule::in($publicAllowed ? [Event::VISIBILITY_MEMBERS, Event::VISIBILITY_PUBLIC] : [Event::VISIBILITY_MEMBERS])],
            'status' => ['required', Rule::in(Event::STATUSES)],
            'registration_open' => ['nullable', 'boolean'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:1000000', 'required_if_accepted:limit_places'],
            'registration_opens_at' => ['nullable', 'date', 'before_or_equal:starts_at', ...($request->filled('registration_closes_at') ? ['before:registration_closes_at'] : [])],
            'registration_closes_at' => ['nullable', 'date', 'before_or_equal:starts_at'],
            'feedback_enabled' => ['nullable', 'boolean'],
            'is_paid' => ['nullable', 'boolean'],
            'limit_places' => ['nullable', 'boolean'],
            // The page's look.
            'cover_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_cover' => ['nullable', 'boolean'],
            'theme' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // In person: a Maps link too when the app asks for one (typed, or the saved venue's).
            'maps_url' => ['nullable', 'url:http,https', 'max:500', ...($conf->require_maps_link ?? false ? ['required_unless:location_type,online'] : [])],
            // The tickets (made into commerce products when saved).
            'tickets' => ['nullable', 'array', 'max:30', 'required_if_accepted:is_paid'],
            'tickets.*.product_id' => ['nullable', 'integer'],
            'tickets.*.name' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'tickets.*.price' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'tickets.*.limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'tickets.*.includes' => ['nullable', 'string', 'max:255'],
            'tickets.*.for' => ['nullable', Rule::in(EventProducts::FOR)],
            'tickets.*.attend' => ['nullable', Rule::in(EventProducts::ATTEND)],
            'child_age' => ['nullable', 'integer', 'min:0', 'max:17'],
            'ask_donation' => ['nullable', 'boolean'],
            'with_membership' => ['nullable', 'boolean'],
            ...EventMeals::settingsRules(),
            'tickets.*.admin_only' => ['nullable', 'boolean'],
            ...EarlyBird::rules('tickets.*.'),
            // Venue and seating: the saved venue, and the zone each ticket is for.
            'venue_id' => ['nullable', 'integer'],
            'venue_arrangement' => ['nullable', 'string', 'max:60'],
            'tickets.*.zone' => ['nullable', 'string', 'max:40'],
            // The feature packs (Choose features); only built packs are kept (EventFeatures::fromInput).
            'features' => ['nullable', 'array', 'max:20'],
            'features.*' => ['string', 'max:40'],
            // The Agenda step (its times are checked below, once the event's are known).
            ...($sent ? [
                'agenda_token' => ['nullable', 'string', 'max:100'],
                'agenda' => ['nullable', 'array', 'max:'.EventSchedule::MAX_ROWS],
                'agenda.*.uid' => ['nullable', 'string', 'max:40'],
                'agenda.*.title' => ['required', 'string', 'max:255'],
                'agenda.*.starts_at' => ['required', 'date'],
                'agenda.*.ends_at' => ['nullable', 'date'],
                'agenda.*.room' => ['nullable', 'string', 'max:80'],
                'agenda.*.speakers' => ['nullable', 'string', 'max:2000'],
                'agenda.*.is_fixed' => ['nullable', 'boolean'],
            ] : []),
            // How people book (super admins only).
            ...BookingLink::rules($request, $event),
        ], [
            ...BookingLink::messages(),
            'tickets.required_if_accepted' => EventWords::t('Add at least one ticket with its price.'),
            'tickets.*.name.required' => EventWords::t('Name the ticket (e.g. Standard).'),
            'tickets.*.name.distinct' => EventWords::t('Two tickets have the same name.'),
            'tickets.*.price.required' => 'Enter the price (0 for free).',
            'agenda.max' => 'At most '.EventSchedule::MAX_ROWS.' items here. Add more on Days and sessions.',
            'agenda.*.title.required' => 'Enter a title.',
            'agenda.*.starts_at.required' => 'When does it start?',
            'capacity.required_if_accepted' => 'How many places?',
            'registration_opens_at.before_or_equal' => 'Registration must open before the event starts.',
            'registration_opens_at.before' => 'Registration must open before its last day to register.',
            'meal_price.required_if' => 'Enter the price of a meal.',
            'meal_price.min' => 'A meal costs ₹1 or more. If people pay nothing for it, choose "Food is included".',
            'venue.required_unless' => 'Where is it? Enter the venue (or choose Online).',
            'theme.regex' => 'Choose a colour.',
            'maps_url.url' => 'Paste the link from Google Maps (it starts with https://).',
            'online_url.required_if' => 'Enter the link people join with.',
            'organisation_id.in' => "You don't manage that organisation.",
            'visibility.in' => 'Public events are switched off for this app.',
        ]);

        $problems = collect($data['tickets'] ?? [])->flatMap(fn (array $t, int $i) => collect(EarlyBird::problems($t, (float) $t['price']))
            ->mapWithKeys(fn (string $message, string $field) => ["tickets.{$i}.{$field}" => $message]));
        if ($problems->isNotEmpty()) {
            throw ValidationException::withMessages($problems->all());
        }

        foreach (['registration_open', 'feedback_enabled', 'is_paid'] as $flag) {
            $data[$flag] = $request->boolean($flag);
        }
        // Places: a number only when limited (the tick box; older clients send just the number).
        if ($request->has('limit_places') && ! $request->boolean('limit_places')) {
            $data['capacity'] = null;
        }
        $booking = BookingLink::columns($data, $request->user(), $event);
        unset($data['limit_places'], $data['cover_image'], $data['remove_cover'], $data['booking_mode'], $data['booking_url'], $data['booking_label'], $data['booking_price_text']);
        $data = $booking + $data;
        $data['theme'] = strtolower(($data['theme'] ?? null) ?: Event::DEFAULT_COLOR);

        // Only what fits where it happens is kept.
        $data['location_type'] = ($data['location_type'] ?? null) ?: Event::LOCATION_IN_PERSON;
        if ($data['location_type'] === Event::LOCATION_ONLINE) {
            $data['venue'] = null;
            $data['address'] = null;
            $data['city'] = null;
            $data['maps_url'] = null;
        } elseif ($data['location_type'] === Event::LOCATION_IN_PERSON) {
            $data['online_url'] = null;
        }
        // In person and online: the venue and the link both stay.

        // Food people pay for needs an order: a free event gets a ticket at ₹0 to go with it.
        if (($data['meal_mode'] ?? null) === EventMeals::PAID && $data['location_type'] !== Event::LOCATION_ONLINE && ! $data['is_paid']) {
            $data['is_paid'] = true;
            $data['tickets'] = [['name' => EventWords::t('Ticket'), 'price' => 0, 'for' => 'everyone']];
        }

        // Times are typed in the organiser's own time zone and stored in UTC.
        foreach (['starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = LocalTime::fromInput($data[$field]);
            }
        }
        $data['times_utc'] = true;

        // Its items on the event's days as typed, and whether the event may move: before anything is saved.
        $data['agenda'] = $sent ? array_values($data['agenda'] ?? []) : null;
        if ($sent || ($agenda && $event)) {
            $problems = app(EventSchedule::class)->agendaProblems($data['agenda'], $data['starts_at'], $data['ends_at'] ?? null, $event, $data['agenda_token'] ?? null);
            if ($problems) {
                throw ValidationException::withMessages($problems);
            }
        }

        return $data;
    }

    /**
     * The event's own columns, and its paid settings' columns (child_age, ask_donation,
     * with_membership, meal_*): only those sent; the tickets are saved by afterSave().
     *
     * @return array{0: array, 1: array}
     */
    private function splitPaid(array $data, ?Event $event): array
    {
        $settings = [];
        if (array_key_exists('child_age', $data)) {
            $settings['child_age'] = $data['child_age'] === null ? Event::PAID_DEFAULTS['child_age'] : (int) $data['child_age'];
        }
        if (array_key_exists('ask_donation', $data)) {
            $settings['ask_donation'] = filter_var($data['ask_donation'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('with_membership', $data)) {
            $settings['with_membership'] = filter_var($data['with_membership'], FILTER_VALIDATE_BOOLEAN);
        }
        // Not sent: as it is (a new event: EventMeals::of).
        if (! empty($data['meal_mode'])) {
            $settings += EventMeals::fromInput($data);
        }
        unset($data['tickets'], $data['agenda'], $data['agenda_token'], $data['child_age'], $data['ask_donation'], $data['with_membership'], $data['meal_mode'], $data['meal_price'], $data['meal_required']);

        return [$data, $settings];
    }

    /** The event's columns from the form's values: the packs chosen as their feature_* columns. */
    private function columns(array $data): array
    {
        $features = (array) ($data['features'] ?? []);
        unset($data['features']);

        return $data + EventFeatures::columns($features);
    }

    /**
     * Venue and seating: the venue (only with the pack ticked, at an in-person
     * event; one of the organisation's), the arrangement it is set up in (one of
     * its own; none: its first), and what each ticket is for: a zone of that
     * arrangement, or one of its price categories ("cat:Gold"). Once people have
     * seats, the venue and its arrangement stay.
     *
     * @return array{0: ?int, 1: ?string, 2: array} [venue id, arrangement, the tickets]
     */
    /**
     * A saved venue chosen in "When and where": what the organiser left empty (the place's name,
     * address, city, Maps link) comes from it, and its seats are used (Venue and seating on).
     */
    private function fromSavedVenue(Request $request): void
    {
        $id = (int) $request->input('venue_id');
        if ($id < 1 || $request->input('location_type') === Event::LOCATION_ONLINE) {
            return;
        }
        $venue = EventVenue::query()->whereKey($id)->whereIn('organisation_id', EventAccess::manageableOrganisationIds($request->user()))->first();
        if (! $venue) {
            return; // seating() says so
        }
        $fill = [];
        foreach (['venue' => $venue->name, 'address' => $venue->address, 'city' => $venue->city, 'maps_url' => $venue->maps_url] as $key => $value) {
            if (trim((string) $request->input($key)) === '' && trim((string) $value) !== '') {
                $fill[$key] = $value;
            }
        }
        $features = (array) $request->input('features', []);
        if (in_array(EventFeatures::VENUE, EventFeatures::available(), true) && ! in_array(EventFeatures::VENUE, $features, true)) {
            $fill['features'] = [...$features, EventFeatures::VENUE];
        }
        if ($fill) {
            $request->merge($fill);
        }
    }

    private function seating(array $data, array $tickets, ?Event $event): array
    {
        $on = in_array(EventFeatures::VENUE, $data['features'] ?? [], true) && ($data['location_type'] ?? null) !== Event::LOCATION_ONLINE;
        $id = $on && ! empty($data['venue_id']) ? (int) $data['venue_id'] : null;
        $venue = $id ? EventVenue::query()->with('zones')->whereKey($id)->where('organisation_id', $data['organisation_id'])->first() : null;
        if ($id && ! $venue) {
            throw ValidationException::withMessages(['venue_id' => 'Choose a venue of this organisation.']);
        }
        $arrangements = $venue ? EventVenues::arrangements($venue) : [];
        $arrangement = $venue ? (trim((string) ($data['venue_arrangement'] ?? '')) ?: null) : null;
        if ($arrangement !== null) {
            $match = collect($arrangements)->first(fn ($a) => strcasecmp($a, $arrangement) === 0);
            if ($match === null) {
                throw ValidationException::withMessages(['venue_arrangement' => "{$venue->name} isn't set up as {$arrangement}: choose one of ".implode(', ', $arrangements).'.']);
            }
            $arrangement = $match === $arrangements[0] ? null : $match; // its first: kept as none
        }
        if ($event && $event->venue_id && ((int) $event->venue_id !== $id || $event->venue_arrangement !== $arrangement)
            && EventPlace::query()->where('event_id', $event->id)->whereNotNull('registration_id')->exists()) {
            throw ValidationException::withMessages([((int) $event->venue_id !== $id ? 'venue_id' : 'venue_arrangement') => 'People have seats at '.($event->seatingVenue?->name ?? 'the venue').': it can\'t change now.']);
        }
        $inUse = $venue ? $venue->zones->filter(fn (EventVenueZone $z) => $z->arrangementName() === ($arrangement ?? $arrangements[0])) : collect();
        $zones = $inUse->pluck('uid')->all();
        $categories = $inUse->flatMap(fn (EventVenueZone $z) => $z->categories())->map(fn ($c) => mb_strtolower($c))->unique()->all();
        $errors = [];
        foreach ($tickets as $i => &$ticket) {
            $zone = $ticket['zone'] ?? null;
            $fits = $zone && (str_starts_with($zone, 'cat:') ? in_array(mb_strtolower(substr($zone, 4)), $categories, true) : in_array($zone, $zones, true));
            if ($zone && ! $fits) {
                if ($venue) {
                    $errors["tickets.{$i}.zone"] = str_starts_with($zone, 'cat:')
                        ? 'No seats of '.$venue->name.' are '.substr($zone, 4).'.'
                        : "That zone isn't in {$venue->name}".(count($arrangements) > 1 ? ' as '.($arrangement ?? $arrangements[0]) : '').'.';
                }
                $ticket['zone'] = null; // no seating: no zones
            }
        }
        unset($ticket);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [$venue?->id, $arrangement, $tickets];
    }

    /** @return int[] the organisations shown: the one worked in, if any, else all managed */
    private function allowedIds(Request $request): array
    {
        $allowed = EventAccess::manageableOrganisationIds($request->user());
        $context = $this->context->id($request->user());

        return $context && in_array($context, $allowed, true) ? [$context] : $allowed;
    }

    /** Another organisation's event looks like a missing one. */
    private function find(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
