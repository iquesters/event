<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\OrderLine;
use Iquesters\Commerce\Services\DiscountCodes;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Commerce\Support\OrderException;
use Iquesters\Event\Contracts\MembershipDetails;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSessionReservation;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Paid registration: the registrant and their guests become one commerce
 * order, one line per person for the ticket they picked (the event's tickets,
 * made as commerce products), plus a donation.
 *
 * A ticket with a membership needs the person's email (the membership is
 * theirs) and isn't for someone who already paid that membership. Admins can
 * also give admin-only tickets (crew, invited guests) and add people without
 * an account.
 *
 * Each line keeps the person (name, gender, meal, ticket, email, phone) in its
 * meta, so community can give them their membership when the order is paid.
 * The registration follows its order's status (see syncFromOrder).
 */
class EventPaidRegistrar
{
    use Loggable;

    public const MAX_PEOPLE = 15;

    public function __construct(private OrderService $orders, private DiscountCodes $codes, private EventSeating $seating, private EventSchedule $schedule) {}

    /** Validation rules of the registration form (registrant, guests, donation, terms). */
    public static function rules(Event $event, bool $admin = false): array
    {
        $genders = array_keys(EventRegistration::genders());
        $meals = EventMeals::values($event, $admin);
        $codes = Phone::codes();
        // A ticket is chosen only when there is a choice; empty: picked by age and membership.
        $tickets = array_map(fn ($t) => (string) $t['product']->id, EventProducts::tickets($event, $admin));
        // A mobile number valid for the country code next to it (every country).
        $phone = ['string', 'max:25', new MobileNumber];
        // The membership module's fields (e.g. school_level, school_year): kept here so
        // validate() passes them on; that module checks them (people()).
        $details = app()->bound(MembershipDetails::class) ? app(MembershipDetails::class) : null;
        $detailRules = [];
        $donationProduct = EventProducts::donationOffered($event);
        $donationLimits = $donationProduct ? $donationProduct->amountLimits() : ['min' => 1, 'max' => null];
        foreach ($details ? array_column($details->fields($event), 'id') : [] as $id) {
            $detailRules[$id] = ['nullable'];
            $detailRules['guests.*.'.$id] = ['nullable'];
        }

        // Meals are for people coming in person, where the event has food (EventMeals); "In person and online": only In person.
        $meal = match (true) {
            // Not asked: whatever is sent is left out (people()).
            $meals === [] => ['nullable'],
            $event->isHybrid() => ['nullable', 'required_if:attend_mode,'.EventRegistration::ATTEND_IN_PERSON, Rule::in($meals)],
            $event->isOnline() => ['nullable', Rule::in($meals)],
            default => ['required', Rule::in($meals)],
        };

        return $detailRules + [
            'attend_mode' => [$event->isHybrid() ? 'required' : 'nullable', Rule::in(array_keys(EventRegistration::ATTEND_MODES))],
            'name' => ['required', 'string', 'max:255'],
            'email' => [$admin ? 'nullable' : 'required', 'email', 'max:255'],
            'phone_code' => ['nullable', Rule::in($codes)],
            'phone' => ['required', ...$phone],
            'gender' => ['required', Rule::in($genders)],
            // Their own, into their profile (foundation PersonGender).
            PersonGender::SAVE => ['nullable', 'boolean'],
            'meal' => $meal,
            'member' => ['nullable', 'boolean'],
            'ticket' => ['nullable', Rule::in($tickets)],
            'guests' => ['nullable', 'array', 'max:'.(self::MAX_PEOPLE - 1)],
            'guests.*.member' => ['nullable', 'boolean'],
            'guests.*.name' => ['required', 'string', 'max:255'],
            'guests.*.relation' => ['required', Rule::in(array_keys(EventRegistration::relations()))],
            'guests.*.gender' => ['required', Rule::in($genders)],
            'guests.*.age_group' => ['required', Rule::in(['adult', 'child'])],
            // In person and online: each guest says how they attend; their meal only when in person.
            'guests.*.attend_mode' => [$event->isHybrid() ? 'required' : 'nullable', Rule::in(array_keys(EventRegistration::ATTEND_MODES))],
            'guests.*.meal' => $event->isHybrid() ? ['nullable', 'required_if:guests.*.attend_mode,'.EventRegistration::ATTEND_IN_PERSON, Rule::in($meals)] : $meal,
            'guests.*.email' => ['nullable', 'email', 'max:255', 'required_if_accepted:guests.*.member'],
            'guests.*.phone_code' => ['nullable', Rule::in($codes)],
            // A guest's mobile is optional; a member's is needed (checked in people(): only an adult can be one).
            'guests.*.phone' => ['nullable', ...$phone],
            'guests.*.ticket' => ['nullable', Rule::in($tickets)],
            // Suggested amounts (set on the donation product): one of them, "other" (then the amount box) or "none".
            'donation_choice' => ['nullable', Rule::in(self::donationChoices($event))],
            // Empty: no donation; else within the donation product's limits (₹1 or more when it sets none).
            // With suggested amounts the box counts only for "Other amount" (else ignored, even if filled before).
            'donation' => [
                ...($donationProduct && $donationProduct->suggestedAmounts() ? ['exclude_unless:donation_choice,other', 'required'] : ['nullable']),
                'numeric', 'min:'.$donationLimits['min'], 'max:'.($donationLimits['max'] ?? 10000000),
            ],
            'accept_terms' => [$admin ? 'nullable' : 'accepted'],
            // Seating: the seats chosen, for the people coming in person in order (none: the best left).
            'seats' => ['nullable', 'array', 'max:'.self::MAX_PEOPLE],
            'seats.*' => ['nullable', 'string', 'max:80'],
            // A free pass or discount code (commerce checks it).
            'code' => ['nullable', 'string', 'max:40'],
            // Schedule: "Which days will you come?" (day uids; EventSchedule::chosenDays checks them).
            'days' => ['nullable', 'array', 'max:'.EventSchedule::MAX_DAYS],
            'days.*' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * The donation's choices on the form: its suggested amounts (as "1000"),
     * "other" and "none". Empty when it suggests none (just the amount box).
     *
     * @return array<int, string>
     */
    public static function donationChoices(Event $event): array
    {
        $product = EventProducts::donationOffered($event);
        $amounts = $product ? $product->suggestedAmounts() : [];

        return $amounts ? [...array_map(fn (float $a) => self::amountKey($a), $amounts), 'other', 'none'] : [];
    }

    /**
     * What is given, from the form: the suggested amount picked, the amount
     * typed for "Other amount" (or, with no suggestions, the amount box), else 0.
     */
    public static function donationAmount(Event $event, array $data): float
    {
        // No donation asked: the amount as sent, so registering refuses it ("This event takes no donations.").
        if (! EventProducts::donationOffered($event)) {
            return max(0, round((float) ($data['donation'] ?? 0), 2));
        }
        $choice = (string) ($data['donation_choice'] ?? '');
        $choices = self::donationChoices($event);
        if ($choices !== []) {
            if ($choice === 'other') {
                return max(0, round((float) ($data['donation'] ?? 0), 2));
            }

            return in_array($choice, $choices, true) && is_numeric($choice) ? round((float) $choice, 2) : 0.0;
        }

        return max(0, round((float) ($data['donation'] ?? 0), 2));
    }

    /** A saved donation as the form's choice: its suggested amount or "other"; empty for none (or without suggestions). */
    public static function donationChoiceOf(?Event $event, float $donation): string
    {
        $choices = $event ? self::donationChoices($event) : [];
        if ($choices === []) {
            return '';
        }
        if ($donation <= 0) {
            return ''; // nothing picked: no donation
        }

        return in_array(self::amountKey($donation), $choices, true) ? self::amountKey($donation) : 'other';
    }

    /** An amount as a choice's value: "1000", "1250.5". */
    private static function amountKey(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    public static function messages(?Event $event = null): array
    {
        // The donation's limits in words, e.g. "₹100 or more".
        $donation = $event ? EventProducts::donationOffered($event) : null;
        $limits = $donation ? $donation->amountLimitsText() : '₹1 or more';

        return [
            'donation.required' => 'Enter the amount you would like to give.',
            'donation_choice.in' => 'Choose one of the amounts, "Other amount" or "No thanks".',
            'donation.min' => "A donation is {$limits} (or leave it empty).",
            'donation.max' => "A donation is {$limits}.",
            'accept_terms.accepted' => 'Please agree to the Terms and the Privacy policy.',
            'attend_mode.required' => 'Choose how you will attend: in person or online.',
            'meal.required_if' => 'Choose the meal.',
            'guests.*.meal.required_if' => 'Choose the meal.',
            'guests.*.attend_mode.required' => 'Choose how this guest will attend: in person or online.',
            'ticket.in' => EventWords::t('Choose one of this event\'s tickets.'),
            'guests.*.ticket.in' => EventWords::t('Choose one of this event\'s tickets.'),
            'guests.*.relation.required' => 'Choose how this guest is related to you.',
            'guests.*.relation.in' => 'Choose how this guest is related to you.',
            'guests.*.email.required_if_accepted' => 'A member needs their email: the membership is theirs.',
        ];
    }

    /** The person's registration that still holds places (waiting for payment or confirmed). */
    public function activeRegistration(Authenticatable $user, Event $event): ?EventRegistration
    {
        return EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->whereIn('status', EventRegistration::ACTIVE_STATUSES)
            ->with('order')
            ->first();
    }

    /**
     * @param  array  $data  validated by rules()
     * @param  array{admin?: bool, by?: ?int}  $options  admin: added from the back office (no deadline, private crew pass, no account needed)
     *
     * @throws \DomainException with a message for the person
     * @throws OrderException
     */
    public function register(Event $event, array $data, ?Authenticatable $user, array $options = []): EventRegistration
    {
        $admin = (bool) ($options['admin'] ?? false);
        $by = $options['by'] ?? ($user ? (int) $user->getAuthIdentifier() : null);
        if (! $event->is_paid) {
            throw new \DomainException('This event has no paid registration.');
        }
        if (! $admin && (! $user || ! EventAccess::mayRegister($user, $event))) {
            throw new \DomainException('Only members of '.$event->organisation?->name.' can register.');
        }
        // Bookings whose time ran out go first: their seats and places are free for this one.
        app(EventBooking::class)->expireDue($event);
        if (! $admin) {
            $this->refuseWhileWaiting($event, $user, $data['code'] ?? null);
        }
        // An admin adds someone: linked to their account when the email has one.
        $userId = $admin ? $this->userIdByEmail($data['email'] ?? null) : (int) $user->getAuthIdentifier();

        // How they attend: chosen on an "In person and online" event, else the event's own way.
        $mode = $event->attendModeFor($data['attend_mode'] ?? null);
        $people = $this->people($event, $data, $admin, $mode);

        try {
            $registration = DB::transaction(function () use ($event, $data, &$people, $admin, $by, $userId, $mode) {
                $event = Event::query()->with('organisation')->whereKey($event->id)->lockForUpdate()->firstOrFail();

                $existing = $userId ? EventRegistration::query()->where('event_id', $event->id)->where('user_id', $userId)->first() : null;
                if ($existing?->isActive()) {
                    throw new \DomainException($admin ? 'This person is already registered.' : "You're already registered.");
                }
                if ($event->status === Event::STATUS_CANCELLED || $event->isPast()) {
                    throw new \DomainException($event->status === Event::STATUS_CANCELLED ? 'This event was cancelled.' : 'This event is over.');
                }
                if (! $admin && ($reason = $event->registrationClosedReason())) {
                    throw new \DomainException($reason);
                }
                // The places limit: everyone, or on an "In person and online" event those coming in person.
                $coming = $event->isHybrid() ? count(array_filter($people, fn ($p) => $p['attend_mode'] === EventRegistration::ATTEND_IN_PERSON)) : count($people);
                $left = $coming > 0 ? $event->seatsLeft() : null;
                if (! $admin && $left !== null && $left < $coming) {
                    $where = $event->isHybrid() ? ' in person (you can still join online)' : '';
                    throw new \DomainException($left === 0 ? "No places are left{$where}." : ($left === 1 ? "Only 1 place is left{$where}." : "Only {$left} places are left{$where}."));
                }
                // The time to book (places limited): from their first seat, else from now. An admin's: none.
                $payBy = $admin ? null : app(EventBooking::class)->deadline($event, $userId, ! empty($data['seats']));
                // Schedule: the days they come (each with room for them); null: every day.
                $days = $this->schedule->chosenDays($event, $data['days'] ?? null, $event->isOnline() ? 0 : $coming, $existing, $admin);

                $values = [
                    'status' => EventRegistration::STATUS_AWAITING_PAYMENT,
                    'pay_by' => null,
                    'cancel_reason' => null,
                    'name' => $people[0]['name'],
                    'email' => $people[0]['email'],
                    'phone' => $people[0]['phone'],
                    'gender' => $people[0]['gender'],
                    'meal' => $people[0]['meal'],
                    // Kept for an "In person and online" event (else the event's own way).
                    'attend_mode' => $event->isHybrid() ? $mode : null,
                    // How many of them join online (each chooses).
                    'online_people' => $event->isHybrid() ? count(array_filter($people, fn ($p) => $p['attend_mode'] === EventRegistration::ATTEND_ONLINE)) : 0,
                    'guests' => count($people) - 1,
                    'adults' => count(array_filter($people, fn ($p) => $p['age_group'] === 'adult')),
                    'children' => count(array_filter($people, fn ($p) => $p['age_group'] === 'child')),
                    'donation' => self::donationAmount($event, $data),
                    'note' => isset($data['note']) ? mb_substr(trim((string) $data['note']), 0, 500) : null,
                    'source' => $admin ? 'admin' : 'self',
                    'terms_accepted_at' => $admin ? null : now(),
                    'added_by' => $admin ? $by : null,
                    'order_id' => null,
                ];
                // A cancelled registration of the same person is used again (one per person per event).
                $registration = $existing
                    ? tap($existing)->update($values)
                    : EventRegistration::create($values + ['event_id' => $event->id, 'user_id' => $userId]);
                $registration->saveDays($days);

                $items = $this->items($event, $registration, $people, $admin, $userId, self::donationAmount($event, $data), $mode);
                // Seating: the seats chosen (else the best left, in each one's ticket's zone).
                $this->seating->take($event, $registration, $people, $userId);
                $order = $this->orders->create($event->organisation, [
                    'user_id' => $userId,
                    'name' => $people[0]['name'],
                    'email' => $people[0]['email'],
                    'phone' => $people[0]['phone'],
                ], $items, [
                    // Numbered by commerce (its order_reference_prefix setting).
                    'source' => $admin ? 'admin' : 'event_registration',
                    'ref_type' => EventRegistration::ORDER_REF,
                    'ref_id' => $registration->id,
                    'admin' => $admin,
                    'by' => $by,
                    'notes' => $event->title,
                    'code' => $data['code'] ?? null,
                ]);

                // Each person with their ticket's name (and seat).
                $registration->savePeople(self::kept($people));
                $registration->saveMeals(EventMeals::countOf($people));
                $registration->update([
                    'order_id' => $order->id,
                    'status' => self::statusFor($order->status) ?? EventRegistration::STATUS_AWAITING_PAYMENT,
                    // Nothing to pay (a free pass): no time to pay either.
                    'pay_by' => $order->status === Order::STATUS_AWAITING_PAYMENT ? $payBy : null,
                ]);
                // The order has the same time to pay: the pay page shows it, and refuses payment after it.
                if ($payBy && $order->status === Order::STATUS_AWAITING_PAYMENT) {
                    $this->orders->payBy($order, $payBy);
                }

                return $registration;
            });
        } catch (OrderException $e) {
            if (! $admin) {
                self::codeRefused($event, $user, $data['code'] ?? null, $e);
            }

            throw $e;
        }

        if (! $admin) {
            PersonGender::saveFrom($user, $data);
        }
        // What they have to pay (its order was made in the transaction above).
        $total = $registration->order()->value('total');
        EventActivity::registered($registration, $event, $by, $total === null ? null : (float) $total, $admin);
        static::logInfo('Paid registration', ['event' => $event->uid, 'registration' => $registration->uid, 'people' => count($people), 'admin' => $admin]);
        // Their message: payment due, or confirmed when there's nothing to pay.
        self::fireWithLink('event.registration.made', $registration->fresh(['order', 'event.organisation', 'user']));

        return $registration->fresh(['order', 'event']);
    }

    /** May the registrant still change who comes (before going on to pay)? */
    public static function mayChange(EventRegistration $registration): bool
    {
        $order = $registration->order;

        // Until the payment details are sent (time to book on) or they go on to pay (off),
        // and while the time to book runs.
        return $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT
            && $order && EventBooking::open($order)
            && ! ($registration->pay_by !== null && $registration->pay_by->lt(Deploying::clock()))
            // Full is fine: they may remove people (adding someone checks the places).
            && $registration->event && ! $registration->event->registrationClosedReason(ignoreFull: true, ignoreOpening: true);
    }

    /** Why the registrant can't change their registration now (mayChange() is false). */
    public static function whyNotChange(EventRegistration $registration): string
    {
        $order = $registration->order;

        return match (true) {
            $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT && $registration->pay_by?->lt(Deploying::clock()) => EventBooking::TIME_UP_NOTE,
            $order && ! $order->isPaid() && ! EventBooking::open($order) => EventBooking::closedReason('changed'),
            $order && $order->isPaid() => 'This registration is paid, so it can no longer be changed. Please contact the organisers.',
            default => 'This registration can no longer be changed.',
        };
    }

    /**
     * Change a registration before payment starts: the same order (its number
     * and pay link stay) with the people as now entered, at today's prices.
     * The places it holds count as free for it; a person added needs a place.
     *
     * @param  array  $data  validated by rules()
     *
     * @throws \DomainException with a message for the person
     * @throws OrderException
     */
    public function change(EventRegistration $registration, array $data, Authenticatable $user): EventRegistration
    {
        $event = $registration->event;
        $userId = (int) $user->getAuthIdentifier();
        if ((int) $registration->user_id !== $userId) {
            throw new \DomainException('This isn\'t your registration.');
        }
        if (! self::mayChange($registration)) {
            throw new \DomainException(self::whyNotChange($registration));
        }

        $this->refuseWhileWaiting($event, $user, $data['code'] ?? null);
        $mode = $event->attendModeFor($data['attend_mode'] ?? null);
        $people = $this->people($event, $data, false, $mode);
        $before = $registration->peopleList();
        $daysBefore = $registration->dayIds();
        $previousTotal = (float) $registration->order?->total;

        try {
            DB::transaction(function () use ($registration, $event, $data, &$people, $userId, $mode, $before) {
                $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
                // The places: those coming in person, with the places this registration already holds free for it.
                $inPerson = fn (array $list) => $event->isHybrid()
                    ? count(array_filter($list, fn ($p) => $registration->attendModeOf((array) $p) === EventRegistration::ATTEND_IN_PERSON))
                    : count($list);
                $coming = $inPerson($people);
                $left = $coming > 0 && $event->seatsLeft() !== null ? $event->seatsLeft() + $inPerson($before) : null;
                if ($left !== null && $left < $coming) {
                    $where = $event->isHybrid() ? ' in person (you can still join online)' : '';
                    throw new \DomainException($left === 1 ? "Only 1 place is left{$where}." : "Only {$left} places are left{$where}.");
                }

                // Schedule: the days they come, as chosen now (not on the form: as before).
                // Not sent: the days as before (none: every day), still checked for those coming now.
                $days = $registration->dayIds();
                if (array_key_exists('days', $data)) {
                    $days = $this->schedule->chosenDays($event, $data['days'], $event->isOnline() ? 0 : $coming, $registration);
                } elseif ($this->schedule->asksDays($event)) {
                    $kept = $event->days()->when($days, fn ($q) => $q->whereIn('id', $days))->pluck('uid')->all();
                    $this->schedule->chosenDays($event, $kept, $event->isOnline() ? 0 : $coming, $registration);
                }

                $items = $this->items($event, $registration, $people, false, $userId, self::donationAmount($event, $data), $mode);
                // Seats: as chosen now, else each person keeps theirs (a new guest gets the best left).
                $this->seating->take($event, $registration, $people, $userId);
                // Gone on to pay but sent nothing yet: open the order again for the change (a new amount to pay).
                if ($registration->order->payment_started_at !== null) {
                    $this->orders->unlockPayment($registration->order, $userId);
                }
                $order = $this->orders->change($registration->order->fresh(), $items, [
                    'by' => $userId,
                    'note' => self::peopleChange($before, $people),
                    // Not asked on the form (no codes any more): the order keeps its own.
                    ...(array_key_exists('code', $data) ? ['code' => (string) $data['code']] : []),
                ]);

                $registration->update([
                    'name' => $people[0]['name'],
                    'email' => $people[0]['email'],
                    'phone' => $people[0]['phone'],
                    'gender' => $people[0]['gender'],
                    'meal' => $people[0]['meal'],
                    'attend_mode' => $event->isHybrid() ? $mode : null,
                    'online_people' => $event->isHybrid() ? count(array_filter($people, fn ($p) => $p['attend_mode'] === EventRegistration::ATTEND_ONLINE)) : 0,
                    'guests' => count($people) - 1,
                    'adults' => count(array_filter($people, fn ($p) => $p['age_group'] === 'adult')),
                    'children' => count(array_filter($people, fn ($p) => $p['age_group'] === 'child')),
                    'donation' => self::donationAmount($event, $data),
                    'status' => self::statusFor($order->status) ?? EventRegistration::STATUS_AWAITING_PAYMENT,
                ]);
                $registration->savePeople(self::kept($people));
                $registration->saveMeals(EventMeals::countOf($people));
                $registration->saveDays($days);
                $registration->recordEdit([
                    self::peopleChange($before, $people),
                    'Total: ₹'.number_format((float) $registration->order->total, 2).' → ₹'.number_format((float) $order->total, 2),
                ], $userId, $registration->user?->name, false);
            });
        } catch (OrderException $e) {
            self::codeRefused($event, $user, $data['code'] ?? null, $e);

            throw $e;
        }

        // Schedule: fewer people now, so no more seats reserved at a session than they are.
        EventAgendaSessionReservation::query()->where('registration_id', $registration->id)->where('seats', '>', count($people))->update(['seats' => count($people)]);

        static::logInfo('Paid registration changed', ['event' => $event->uid, 'registration' => $registration->uid, 'people' => count($people)]);

        // The new total in a message (the first one's amount is out of date); confirmed when nothing is left to pay.
        $fresh = $registration->fresh(['order', 'event.organisation', 'user']);
        EventActivity::registrationChanged($registration, $event, array_filter([
            'people' => [count($before), count($people)],
            'total' => [$previousTotal, (float) $fresh?->order?->total],
            'days' => [$daysBefore ?? 'Every day', $registration->dayIds() ?? 'Every day'],
        ], fn (array $change) => $change[0] !== $change[1]), EventActivity::personFields($before, $people), $userId);
        $changes = self::peopleChange($before, $people);
        self::fireWithLink('event.registration.changed', $fresh, [
            'changes' => $changes === 'Changed the registration' ? 'details of the people in it' : $changes,
            'previous_total' => $previousTotal,
        ]);

        return $registration->fresh(['order', 'event']);
    }

    /** Fires the hook; confirmed at once (nothing to pay), those joining online get their link first. */
    private static function fireWithLink(string $hook, EventRegistration $registration, array $data = []): void
    {
        if ($registration->order?->isPaid() && $registration->anyOnline()) {
            Hook::fire('event.registration.online', $registration);
        }
        Hook::fire($hook, $registration, $data);
    }

    /** The people as saved: without what only registering needed. */
    private static function kept(array $people): array
    {
        return array_map(fn (array $p) => array_diff_key($p, ['seat_zone' => 1, 'seat_category' => 1, 'seat_key' => 1, 'ticket_zone' => 1]), $people);
    }

    /** "Added Amit; removed Bina" (by name; people keep their place by name and role). */
    private static function peopleChange(array $before, array $after): string
    {
        $names = fn (array $list) => array_map(fn ($p) => trim((string) ($p['name'] ?? '')), array_slice($list, 1));
        $added = array_values(array_diff($names($after), $names($before)));
        $removed = array_values(array_diff($names($before), $names($after)));

        return implode('; ', array_filter([
            $added ? 'Added '.implode(', ', $added) : null,
            $removed ? 'Removed '.implode(', ', $removed) : null,
            ! $added && ! $removed ? 'Changed the registration' : null,
        ]));
    }

    /**
     * Cancel a registration whose order isn't paid (its order is cancelled too, giving back stock).
     *
     * @return bool false: left as it is, since they paid or sent their payment just now (only for a
     *              booking whose time ran out)
     */
    public function cancel(EventRegistration $registration, ?int $by = null, ?string $reason = null, bool $admin = false): bool
    {
        $order = $registration->order;
        if ($order?->isPaid() && (float) $order->total > 0) {
            throw new \DomainException('This registration is paid. Please contact the organisers to cancel it.');
        }
        // Payment details sent (or, without a time to book, gone on to pay): they may have paid
        // already, so the organisers cancel it if needed.
        if (! $admin && $order && ! $order->isPaid() && ! EventBooking::open($order)) {
            throw new \DomainException(EventBooking::closedReason('cancelled'));
        }
        $wasActive = $registration->isActive();
        // Its order's change comes back to syncFromOrder(): not a second entry.
        self::$cancelling = (int) $registration->id;
        try {
            $cancelled = DB::transaction(function () use ($registration, $order, $by, $reason) {
                // A free order stays paid (nothing to give back); an unpaid one is cancelled.
                if ($order && ! $order->isPaid() && $order->status !== Order::STATUS_CANCELLED) {
                    if ($reason !== EventBooking::NOT_PAID_IN_TIME) {
                        $this->orders->cancel($order, $reason ?? 'Registration cancelled', $by);
                    } elseif (! $this->orders->expire($order, $reason, $by)) {
                        return false;
                    }
                } elseif ($order?->isComplimentary()) {
                    // A free pass goes back, for someone else.
                    $this->codes->release($order);
                }
                $registration->update([
                    'status' => EventRegistration::STATUS_CANCELLED,
                    'cancel_reason' => $reason !== null ? mb_substr($reason, 0, 120) : null,
                    'pay_by' => null,
                ]);

                return true;
            });
        } finally {
            self::$cancelling = null;
        }
        if (! $cancelled) {
            return false;
        }
        $late = $reason === EventBooking::NOT_PAID_IN_TIME;
        if ($wasActive) {
            EventActivity::cancelled($registration, $registration->event, $late ? EventActivity::BY_TIME : ($admin ? EventActivity::BY_ORGANISER : EventActivity::BY_PERSON), $by);
            if (! $late) { // EventBooking writes that line
                static::logInfo('Registration cancelled', ['event' => $registration->event?->uid, 'registration' => $registration->uid, 'by' => $by]);
            }
            Hook::fire('event.registration.cancelled', $registration, ['by' => $late ? 'time' : ($admin ? 'organiser' : 'person')]);
        }

        return true;
    }

    /** The registration being cancelled now, by cancel(). */
    private static ?int $cancelling = null;

    /** The order's status changed (commerce OrderStatusChanged): the registration follows it. */
    public static function syncFromOrder(Order $order): void
    {
        if ($order->ref_type !== EventRegistration::ORDER_REF || ! $order->ref_id) {
            return;
        }
        $status = self::statusFor($order->status);
        $registration = EventRegistration::query()->whereKey($order->ref_id)->first();
        if ($status && $registration && $registration->status !== $status) {
            $before = $registration->status;
            $values = ['status' => $status];
            // The organisers turned the payment down: a new time to pay (where there's a clock).
            if ($status === EventRegistration::STATUS_AWAITING_PAYMENT && $registration->status === EventRegistration::STATUS_UNDER_REVIEW) {
                $values['pay_by'] = app(EventBooking::class)->renewed($registration);
                app(OrderService::class)->payBy($order, $values['pay_by']);
            } elseif ($status !== EventRegistration::STATUS_AWAITING_PAYMENT) {
                $values['pay_by'] = null;
            }
            $registration->update($values);
            if (self::$cancelling !== (int) $registration->id) {
                if ($status === EventRegistration::STATUS_CANCELLED) {
                    EventActivity::cancelled($registration, $registration->event, EventActivity::BY_ORDER);
                    // An admin cancelled the order, or the system did (its buyer deleted their account).
                    Hook::fire('event.registration.cancelled', $registration, ['by' => $order->updated_by ? 'order' : 'system']);
                }
                static::logInfo('Registration follows its order', ['registration' => $registration->uid, 'order' => $order->uid, 'from' => $before, 'to' => $status, 'by' => auth()->id()]);
            }
            // Paid and joining online: their link.
            if ($status === EventRegistration::STATUS_REGISTERED && $registration->anyOnline()) {
                Hook::fire('event.registration.online', $registration);
            }
        }
    }

    public static function statusFor(string $orderStatus): ?string
    {
        return match ($orderStatus) {
            Order::STATUS_PAID => EventRegistration::STATUS_REGISTERED,
            Order::STATUS_UNDER_REVIEW => EventRegistration::STATUS_UNDER_REVIEW,
            Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED => EventRegistration::STATUS_AWAITING_PAYMENT,
            Order::STATUS_CANCELLED => EventRegistration::STATUS_CANCELLED,
            default => null,
        };
    }

    /**
     * The tickets people can pick, for the event page.
     *
     * @return array<int, array{product_id: int, name: string, price: float, includes: ?string, left: ?int}> left: null when not limited
     */
    public static function prices(Event $event): array
    {
        $all = EventProducts::tickets($event);
        $sellsMembership = EventProducts::sellsMembership($event);
        // The tickets people pay for; a bundle with membership isn't a line of its own but
        // a note on its ticket ("Membership 2027 included" or "with Membership 2027: ₹900").
        $lines = collect($all)
            ->filter(fn ($t) => ! $t['bundle'] && $t['product']->isOnSale())
            ->mapWithKeys(fn ($t) => [(int) $t['product']->id => ['product_id' => (int) $t['product']->id, 'name' => $t['name'], 'price' => $t['product']->priceNow(), 'regular_price' => (float) $t['product']->price, 'price_note' => $t['product']->phaseText(), 'includes' => $t['includes'] ?? null, 'left' => $t['product']->stockLeft(), 'membership' => null]])
            ->all();
        foreach ($all as $t) {
            if (! $t['bundle'] || ! $sellsMembership || ! $t['product']->isOnSale()) {
                continue;
            }
            $ticketId = (int) collect($t['ticket_ids'] ?? [])->first(fn ($id) => isset($lines[(int) $id]));
            if (! $ticketId || $lines[$ticketId]['membership'] !== null) {
                continue;
            }
            $ticketIds = array_map('intval', $t['ticket_ids'] ?? []);
            $membership = $t['product']->bundleItems->pluck('product')->filter()
                ->reject(fn ($p) => in_array((int) $p->id, $ticketIds, true))
                ->pluck('name')->implode(' + ');
            $price = $t['product']->priceNow();
            $lines[$ticketId]['membership'] = [
                'name' => $membership ?: $t['name'],
                // How long it lasts (its product in commerce), e.g. "valid 1 Jan 2027 – 31 Dec 2027".
                'validity' => EventProducts::membershipValidity($t),
                // null: the same price as the ticket (the membership costs nothing extra).
                'price' => abs($price - $lines[$ticketId]['price']) < 0.005 ? null : $price,
            ];
        }

        return array_values($lines);
    }

    /**
     * What the form as filled in so far costs (shown before the terms): each
     * person's ticket, as the order will pick it, the donation and the total.
     * Lenient: a half-filled person is priced as an adult without membership.
     *
     * @return array{lines: array<int, array{who: string, ticket: ?string, price: ?float, discount: float}>, donation: float, discount: float, code: ?array{code: string, ok: bool, message: string}, total: float}
     */
    public function quote(Event $event, array $data, ?Authenticatable $user): array
    {
        $userId = $user ? (int) $user->getAuthIdentifier() : null;
        $sellsMembership = EventProducts::sellsMembership($event);
        $people = [['who' => trim((string) ($data['name'] ?? '')) ?: 'You', 'age_group' => 'adult', 'member' => $sellsMembership, 'email' => $data['email'] ?? null, 'meal' => $data['meal'] ?? null, 'ticket_id' => (int) ($data['ticket'] ?? 0) ?: null]];
        foreach (array_values(array_filter((array) ($data['guests'] ?? []), 'is_array')) as $i => $guest) {
            $age = ($guest['age_group'] ?? 'adult') === 'child' ? 'child' : 'adult';
            $people[] = [
                'who' => trim((string) ($guest['name'] ?? '')) ?: 'Guest '.($i + 1),
                'age_group' => $age,
                'member' => $sellsMembership && $age === 'adult' && filter_var($guest['member'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'email' => $guest['email'] ?? null,
                'mode' => $event->attendModeFor($guest['attend_mode'] ?? null),
                'meal' => $guest['meal'] ?? null,
                'ticket_id' => (int) ($guest['ticket'] ?? 0) ?: null,
            ];
        }
        // How the registrant attends (each guest says their own).
        $people[0]['mode'] = $event->attendModeFor($data['attend_mode'] ?? null);
        $lines = [];
        $items = [];
        // Seats chosen so far: each one's ticket is the one for their seat's zone.
        try {
            $seats = $this->seating->seatsFor($event, $data['seats'] ?? null, array_column($people, 'mode'), lenient: true);
        } catch (\DomainException) {
            $seats = [];
        }
        try {
            $mealProduct = EventMeals::product($event);
        } catch (\DomainException) {
            $mealProduct = null; // said when they register
        }
        foreach ($people as $index => $person) {
            $email = ($e = mb_strtolower(trim((string) $person['email']))) !== '' ? $e : null;
            try {
                $ticket = EventProducts::choose($event, $person['age_group'], $person['member'], $person['ticket_id'], false,
                    fn (int $membershipId) => $this->hasMembership($membershipId, $index === 0 ? $userId : null, $email), $person['who'], $person['mode'], $seats[$index] ?? null);
                $lines[$index] = ['who' => $person['who'], 'ticket' => $ticket['name'], 'price' => $ticket['product']->priceNow(), 'discount' => 0.0];
                $items[] = ['product' => $ticket['product'], 'meta' => ['person' => $index]];
            } catch (\DomainException $e) {
                // No price yet: the line says why, e.g. "Choose a ticket".
                $why = ucfirst(rtrim(Str::after($e->getMessage(), $person['who'].': '), '.'));
                $lines[$index] = ['who' => $person['who'], 'ticket' => $why, 'price' => null, 'discount' => 0.0];
            }
            $answer = EventMeals::answer($event, $person['meal'], $person['mode'] === EventRegistration::ATTEND_IN_PERSON);
            if ($mealProduct && $answer) {
                $lines["meal-{$index}"] = ['who' => $person['who'], 'ticket' => 'Meal ('.EventRegistration::mealLabel($answer).')', 'price' => $mealProduct->priceNow(), 'discount' => 0.0];
                $items[] = ['product' => $mealProduct, 'meta' => ['person' => "meal-{$index}"]];
            }
        }
        // As the order will price it: early bird while it lasts, and a code (or why it can't be used).
        ['people' => $priced, 'code' => $code] = $this->priced($event, $items, $data['code'] ?? null, $user);
        foreach ($priced as $index => $ticket) {
            $lines[$index] = array_merge($lines[$index], ['price' => $ticket['price'], 'discount' => $ticket['off']]);
            if ($ticket['phase']) {
                $lines[$index]['ticket'] .= ' · '.$ticket['phase'];
            }
        }
        $discount = round(array_sum(array_column($lines, 'discount')), 2);
        $donation = EventProducts::donationOffered($event) ? self::donationAmount($event, $data) : 0.0;

        $lines = array_values($lines);

        return [
            'lines' => $lines,
            'donation' => $donation,
            'discount' => $discount,
            'code' => $code,
            'total' => round(array_sum(array_map(fn ($l) => (float) $l['price'], $lines)) - $discount + $donation, 2),
        ];
    }

    /**
     * Each person's ticket at what the order would charge for it now.
     *
     * @return array{people: array<int, array{price: float, off: float, phase: ?string}>, code: ?array{code: string, ok: bool, message: string}}
     */
    private function priced(Event $event, array $items, mixed $code, ?Authenticatable $user): array
    {
        if ($items === []) {
            return ['people' => [], 'code' => null];
        }
        // Too many codes refused (someone guessing): priced without it, and told to wait.
        $typed = is_string($code) ? trim(mb_substr($code, 0, 40)) : '';
        $waiting = $typed !== '' ? self::codeWait($event, $user) : null;
        if ($waiting) {
            $code = null;
        }
        try {
            $quote = $this->orders->quote($event->organisation, $items, [
                'code' => is_string($code) ? mb_substr($code, 0, 40) : null,
                'user_id' => $user ? (int) $user->getAuthIdentifier() : null,
                // Changing a registration: the uses its order has don't count against it.
                'order' => $user ? $this->activeRegistration($user, $event)?->order : null,
            ]);
        } catch (OrderException) {
            // Something else is wrong (e.g. a ticket went off sale): said when they register.
            return ['people' => [], 'code' => null];
        }
        $people = [];
        foreach ($quote['lines'] as $line) {
            $person = $line['meta']['person'];
            $people[$person] = [
                'price' => round(($people[$person]['price'] ?? 0) + ($line['price'] + $line['code_off']) * $line['quantity'], 2),
                'off' => round(($people[$person]['off'] ?? 0) + $line['code_off'] * $line['quantity'], 2),
                'phase' => $people[$person]['phase'] ?? $line['meta']['price_phase'] ?? null,
            ];
        }

        if ($typed !== '' && ! $waiting && $quote['code'] && ! $quote['code']['ok']) {
            self::remember($event, $user, $typed);
        }

        return ['people' => $people, 'code' => $waiting
            ? ['code' => mb_strtoupper($typed), 'ok' => false, 'message' => $waiting]
            : ($quote['code'] ? array_intersect_key($quote['code'], ['code' => 1, 'ok' => 1, 'message' => 1]) : null)];
    }

    /**
     * Different codes one person may have had refused at one event (while working out the
     * total or registering) before waiting: codes can't be guessed. Each code counts once,
     * so typing one, or changing other fields with a wrong one in the box, isn't held up.
     */
    private const CODE_TRIES = 15;

    /** Minutes the person waits, from the last code refused. */
    private const CODE_WAIT = 10;

    private static function codeKey(Event $event, ?Authenticatable $user): string
    {
        return 'event-code:'.$event->id.':'.($user ? 'u'.$user->getAuthIdentifier() : 'ip'.request()->ip());
    }

    /** "Too many codes tried…" while the person must wait, else null. */
    private static function codeWait(Event $event, ?Authenticatable $user): ?string
    {
        $tried = Cache::get(self::codeKey($event, $user));
        if (! is_array($tried) || count($tried['codes'] ?? []) < self::CODE_TRIES) {
            return null;
        }
        $minutes = max(1, (int) ceil((($tried['until'] ?? 0) - now()->getTimestamp()) / 60));

        return "Too many codes tried. Please try again in {$minutes} ".($minutes === 1 ? 'minute' : 'minutes').'.';
    }

    /** A code refused: counted (once each). */
    private static function remember(Event $event, ?Authenticatable $user, string $code): void
    {
        $key = self::codeKey($event, $user);
        $tried = Cache::get($key);
        $codes = is_array($tried) ? (array) ($tried['codes'] ?? []) : [];
        $code = mb_strtoupper(trim($code));
        if (! in_array($code, $codes, true)) {
            $codes[] = $code;
        }
        $until = now()->addMinutes(self::CODE_WAIT);
        Cache::put($key, ['codes' => array_slice($codes, -50), 'until' => $until->getTimestamp()], $until);
    }

    /** The order refused the code they sent: counted. */
    private static function codeRefused(Event $event, ?Authenticatable $user, mixed $code, OrderException $e): void
    {
        if (is_string($code) && trim($code) !== '' && isset($e->errors['code'])) {
            self::remember($event, $user, $code);
        }
    }

    /**
     * Registering or changing with a code while the person must wait: refused.
     *
     * @throws OrderException on the code's field
     */
    private function refuseWhileWaiting(Event $event, ?Authenticatable $user, mixed $code): void
    {
        if (is_string($code) && trim($code) !== '' && ($wait = self::codeWait($event, $user))) {
            throw OrderException::for('code', $wait);
        }
    }

    /** @return array<int, array{name: string, email: ?string, phone: ?string, gender: string, meal: string, age_group: string, ticket_id: int, role: string}> */
    private function people(Event $event, array $data, bool $admin = false, ?string $mode = null): array
    {
        // Membership details (e.g. the school they completed): checked by the membership module.
        $details = app()->bound(MembershipDetails::class) ? app(MembershipDetails::class) : null;
        $fieldIds = $details ? array_column($details->fields($event), 'id') : [];
        $errors = [];

        $sellsMembership = EventProducts::sellsMembership($event);
        $person = function (array $p, string $role, string $at) use ($event, $details, $fieldIds, &$errors, $sellsMembership, $admin, $mode) {
            // How they attend: the registrant as chosen at the top, a guest their own way; meals only in person.
            $way = $role === 'registrant' ? ($mode ?? $event->attendModeFor(null)) : $event->attendModeFor($p['attend_mode'] ?? null);
            $inPerson = $way === EventRegistration::ATTEND_IN_PERSON;
            // The person registering joins (no question); a guest when ticked; an admin says for each.
            $member = $sellsMembership && ($p['age_group'] ?? 'adult') !== 'child'
                && (($role === 'registrant' && ! $admin) || filter_var($p['member'] ?? false, FILTER_VALIDATE_BOOLEAN));
            // A member is an adult (the form offers no "Child" after "Joining as a member?" Yes).
            if ($sellsMembership && ($p['age_group'] ?? 'adult') === 'child' && filter_var($p['member'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $errors[$at.'age_group'] = 'A child can’t join as a member: choose Adult, or answer No to “Joining as a member?”.';
            }
            $phone = trim((string) ($p['phone'] ?? ''));
            // A guest's mobile is optional; a guest joining as a member needs one (the membership is theirs).
            if ($member && $role === 'guest' && $phone === '' && ! $admin) {
                $errors[$at.'phone'] = 'A member needs their mobile number.';
            }
            $kept = [];
            if ($member && $details) {
                [$kept, $fieldErrors] = $details->validate($event, array_intersect_key($p, array_flip($fieldIds)));
                foreach ($fieldErrors as $field => $message) {
                    $errors[$at.$field] = $message;
                }
            }

            return [
                'name' => trim((string) $p['name']),
                'email' => ($e = trim((string) ($p['email'] ?? ''))) !== '' ? mb_strtolower($e) : null,
                // With its country code: "+91 98000 00001".
                // With its country code, tidied: "+91 98000 00001".
                'phone' => $phone !== '' ? (Phone::format($p['phone_code'] ?? Phone::defaultCode(), $phone) ?? trim(($p['phone_code'] ?? Phone::defaultCode()).' '.$phone)) : null,
                'gender' => (string) $p['gender'],
                'meal' => EventMeals::answer($event, $p['meal'] ?? null, $inPerson),
                'attend_mode' => $way,
                'age_group' => ($p['age_group'] ?? 'adult') === 'child' ? 'child' : 'adult',
                // A guest's relation to the person registering.
                'relation' => $role === 'guest' && isset(EventRegistration::relations()[$p['relation'] ?? '']) ? (string) $p['relation'] : null,
                'member' => $member,
                'member_details' => $kept,
                // What they entered (e.g. school_level, school_year), to show again when the details are corrected.
                'member_input' => $member && $details ? array_intersect_key($p, array_flip($fieldIds)) : [],
                'ticket_id' => ! empty($p['ticket']) ? (int) $p['ticket'] : null,
                'role' => $role,
            ];
        };
        $people = [$person($data, 'registrant', '')];
        foreach (array_values((array) ($data['guests'] ?? [])) as $i => $guest) {
            $people[] = $person($guest, 'guest', "guests.{$i}.");
        }
        if (count($people) > self::MAX_PEOPLE) {
            throw new \DomainException('At most '.self::MAX_PEOPLE.' people in one registration.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        // Seating: each one coming in person gets the seat chosen for them, in order.
        foreach ($this->seating->seatsFor($event, $data['seats'] ?? null, array_column($people, 'attend_mode')) as $index => $seat) {
            $people[$index]['seat_key'] = $seat['key'];
            $people[$index]['seat_zone'] = $seat['zone'];
            $people[$index]['seat_category'] = $seat['category'];
        }

        return $people;
    }

    /**
     * One line per person: their ticket. A ticket with a membership needs the
     * person's email (the membership is theirs) and isn't for someone who
     * already paid that membership.
     */
    private function items(Event $event, EventRegistration $registration, array &$people, bool $admin, ?int $userId, float $donation, ?string $mode = null): array
    {
        $items = [];
        $seen = [];
        // A paid meal: a line of its own next to the person's ticket.
        $meal = EventMeals::product($event);
        foreach ($people as $index => &$person) {
            // By age, and with membership for a member (unless they already have it); or the one they chose.
            $ticket = EventProducts::choose(
                $event,
                $person['age_group'],
                $person['member'],
                $person['ticket_id'],
                $admin,
                fn (int $membershipId) => $this->hasMembership($membershipId, $index === 0 ? $userId : null, $person['email']),
                $person['name'],
                $person['attend_mode'] ?? $mode,
                isset($person['seat_zone']) ? ['zone' => $person['seat_zone'], 'category' => $person['seat_category'] ?? null] : null,
            );
            $person['ticket'] = $ticket['name'];
            // Seating: someone without a chosen seat sits where their ticket is for (a zone, a category).
            $person['ticket_zone'] = $ticket['zone'] ?? null;
            // Its product: to check it still fits when they change how they attend.
            $person['ticket_product_id'] = (int) $ticket['product']->id;
            $membershipId = (int) ($ticket['membership_product_id'] ?? 0);
            $person['with_membership'] = $membershipId > 0;
            if ($membershipId) {
                if (! $person['email']) {
                    throw new \DomainException(EventWords::t("{$person['name']}: a ticket with membership needs their email (the membership is theirs)."));
                }
                if (in_array($person['email'], $seen, true)) {
                    throw new \DomainException(EventWords::t("{$person['email']} is on two tickets with membership."));
                }
                if ($this->hasMembership($membershipId, $index === 0 ? $userId : null, $person['email'])) {
                    throw new \DomainException(EventWords::t("{$person['name']} already has this membership: choose a ticket without it."));
                }
                $seen[] = $person['email'];
            }
            $items[] = ['product' => (int) $ticket['product']->id, 'meta' => array_filter([
                'person' => $person['name'],
                'gender' => EventRegistration::genderLabel($person['gender']) ?: null,
                'meal' => EventRegistration::mealLabel($person['meal']) ?: null,
                'attend' => $event->isHybrid() ? EventRegistration::ATTEND_MODES[$person['attend_mode'] ?? $mode] ?? null : null,
                'relation' => EventRegistration::relationLabel($person['relation'] ?? null) ?: null,
                'age_group' => $person['age_group'],
                'ticket' => $ticket['name'],
                'role' => $person['role'],
                'email' => $person['email'],
                'phone' => $person['phone'],
                'user_id' => $index === 0 ? $userId : null,
                'event' => $event->uid,
                'registration' => $registration->uid,
                // For the membership module (e.g. the school they completed).
                'member_details' => $membershipId && $person['member_details'] !== [] ? $person['member_details'] : null,
            ], fn ($v) => $v !== null && $v !== '')];
            unset($person['meal_price']);
            if ($meal && $person['meal']) {
                // What they pay for it, kept with them: it can't be dropped or added once paid.
                $person['meal_price'] = (float) $meal->priceNow();
                $items[] = ['product' => (int) $meal->id, 'meta' => array_filter([
                    'what' => EventMeals::LINE,
                    'person' => $person['name'],
                    'meal' => EventRegistration::mealLabel($person['meal']),
                    'role' => $person['role'],
                    'user_id' => $index === 0 ? $userId : null,
                    'event' => $event->uid,
                    'registration' => $registration->uid,
                ], fn ($v) => $v !== null && $v !== '')];
            }
        }
        unset($person);

        if ($donation > 0) {
            $product = EventProducts::donationOffered($event);
            if (! $product) {
                throw new \DomainException('This event takes no donations.');
            }
            $items[] = ['product' => (int) $product->id, 'amount' => $donation, 'meta' => ['registration' => $registration->uid]];
        }

        return $items;
    }

    /** Already paid this membership (by their account, or the email on a paid line)? */
    private function hasMembership(int $membershipProductId, ?int $userId, ?string $email): bool
    {
        if (! $userId && ! $email) {
            return false;
        }

        return OrderLine::query()
            ->where('product_id', $membershipProductId)
            ->whereHas('order', fn ($q) => $q->whereIn('status', [Order::STATUS_PAID, Order::STATUS_UNDER_REVIEW]))
            ->with('order:id,user_id,status')
            ->get(['id', 'order_id'])
            ->contains(function (OrderLine $line) use ($userId, $email) {
                $meta = (array) $line->meta;

                return ($userId && ((int) ($meta['user_id'] ?? 0) === $userId))
                    || ($email && mb_strtolower((string) ($meta['email'] ?? '')) === $email);
            });
    }

    private function userIdByEmail(?string $email): ?int
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }
        $id = UserModel::query()->whereRaw('LOWER(email) = ?', [$email])->value('id');

        return $id ? (int) $id : null;
    }
}
