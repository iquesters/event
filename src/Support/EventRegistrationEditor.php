<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Contracts\MembershipDetails;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Correcting a paid registration's details: names, mobiles, gender, meals and
 * a member's details (e.g. their batch). What decides the price or who owns a
 * membership stays as it is: adult or child, membership, tickets, the number
 * of guests, and a member's email. The person registering may correct theirs
 * until registration closes; the event's admins at any time. Each change is
 * kept in the registration's history; an unpaid order's lines follow.
 */
class EventRegistrationEditor
{
    use Loggable;

    /** The form people use on the event page ({uid} = the event): event-registration-edit-{uid}. */
    public static function slug(Event $event): string
    {
        return 'event-registration-edit-'.strtolower($event->uid);
    }

    /** The admins' form ({uid} = the registration): event-registration-admin-edit-{uid}. */
    public static function adminSlug(Event $event): string
    {
        return 'event-registration-admin-edit-'.strtolower($event->uid);
    }

    /** May this person correct the registration? Admins: while it isn't cancelled. The registrant: their own, until registration closes. */
    public static function mayEdit(?Authenticatable $user, EventRegistration $registration, bool $admin = false): bool
    {
        if (! $registration->isActive() || ! $registration->hasPeople()) {
            return false;
        }
        if ($admin) {
            return true;
        }

        return $user && (int) $registration->user_id === (int) $user->getAuthIdentifier()
            && $registration->event && ! $registration->event->registrationClosedReason();
    }

    /** The form (form schema) for an event. */
    public static function form(Event $event, bool $admin): array
    {
        $details = app()->bound(MembershipDetails::class) ? app(MembershipDetails::class) : null;
        $memberFields = $details ? $details->fields($event) : [];
        $member = ['field' => 'member', 'equals' => true];
        $guestMember = ['field' => 'member', 'equals' => true];
        $pairs = fn (array $map) => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($map), $map);
        $codes = Phone::options();
        $age = (int) $event->paid('child_age');
        // Meals are for those coming in person, where the event has food (EventMeals); "In person and online": only while In person.
        $hybrid = $event->isHybrid();
        $meal = EventMeals::editField($event);
        $meals = $meal ? [$hybrid ? $meal + ['showWhen' => ['field' => 'attend_mode', 'equals' => EventRegistration::ATTEND_IN_PERSON]] : $meal] : [];

        $fields = [
            // In person and online: switch how everyone attends (when their tickets allow it).
            ...($hybrid ? [
                ['id' => 'attending', 'type' => 'section', 'label' => 'How '.($admin ? 'they' : 'you').' will attend', 'description' => 'You, and each guest below, can switch how you attend when the tickets are for both ways (the price stays the same).'],
                ['id' => 'attend_mode', 'label' => 'Attending', 'type' => 'radio', 'required' => true, 'options' => $pairs(EventRegistration::ATTEND_MODES)],
            ] : []),
            ['id' => 'you', 'type' => 'section', 'label' => $admin ? 'The person registering' : 'Your details', 'description' => 'Correct names, mobile numbers, meals and details. Tickets, adult or child, membership and the number of guests stay as they are.'],
            ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255],
            ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'readonly' => true, 'helperText' => 'The email of the account (a membership is theirs).'] + ($admin ? [] : ['verify' => 'self']),
            ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'required' => true, 'default' => Phone::defaultCode(), 'options' => $codes],
            // Their own mobile: Verify, then a tick; an organiser correcting it: the country code in the box only.
            ['id' => 'phone', 'label' => EventWords::mobile(), 'type' => 'tel', 'required' => true, 'maxLength' => 20, 'placeholder' => 'e.g. 98000 00000', 'codeField' => 'phone_code'] + ($admin ? [] : ['verify' => 'self']),
            ['id' => 'gender', 'label' => 'Gender', 'type' => 'select', 'required' => true] + EventRegistration::genderOptions(),
            ...$meals,
            // A member's details (e.g. what they completed at the school), when they are one.
            ...array_map(fn ($f) => $f + ['showWhen' => $member], $memberFields),
            ['id' => 'people', 'type' => 'section', 'label' => 'Guests', 'description' => 'To add or remove a guest, or change who is an adult, a child or a member, '.($admin ? 'cancel and add the registration again (if not paid), or use Add attendee.' : 'please contact the organisers.')],
            [
                'id' => 'guests',
                'type' => 'repeater',
                'rowLabel' => 'Guest',
                // The same guests: none added or removed here.
                'fixedRows' => true,
                'fields' => [
                    ['id' => 'age_group', 'label' => 'Adult or child', 'type' => 'select', 'readonly' => true, 'options' => [['value' => 'adult', 'label' => 'Adult (over '.$age.')'], ['value' => 'child', 'label' => 'Child ('.$age.' or under)']]],
                    ['id' => 'member', 'label' => 'Joining as a member?', 'type' => 'checkbox', 'readonly' => true],
                    ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                    ['id' => 'relation', 'label' => $admin ? 'Relation to the registrant' : 'Relation to you', 'type' => 'select', 'required' => true] + EventRegistration::relationOptions(),
                    // In person and online: each guest chooses; their meal shows after "In person" (this card's own field).
                    ...($hybrid ? [['id' => 'attend_mode', 'label' => 'Attending', 'type' => 'radio', 'required' => true, 'default' => EventRegistration::ATTEND_IN_PERSON, 'options' => $pairs(EventRegistration::ATTEND_MODES)]] : []),
                    ['id' => 'gender', 'label' => 'Gender', 'type' => 'select', 'required' => true] + EventRegistration::genderOptions(),
                    ...$meals,
                    ...array_map(fn ($f) => $f + ['showWhen' => $guestMember], $memberFields),
                    // A member's email can't change (the membership is theirs); others' can.
                    ['id' => 'member_email', 'label' => 'Email', 'type' => 'email', 'readonly' => true, 'showWhen' => $guestMember],
                    ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'maxLength' => 255, 'showWhen' => ['field' => 'member', 'equals' => false]],
                    ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'default' => Phone::defaultCode(), 'options' => $codes, 'showWhen' => ['field' => 'age_group', 'equals' => 'adult']],
                    // Optional; a member's is needed.
                    ['id' => 'phone', 'label' => EventWords::mobile(), 'type' => 'tel', 'maxLength' => 20, 'placeholder' => 'e.g. 98000 00000', 'showWhen' => ['field' => 'age_group', 'equals' => 'adult']]
                    + ($admin ? [] : ['requiredWhen' => $guestMember]),
                ],
            ],
        ];

        return [
            'endpoint' => $admin ? '/events/manage/registrations/{uid}' : '/events/{uid}/registration',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save changes',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'defaultFieldSize' => 'auto',
            'disableSnackbar' => true,
            'fields' => $fields,
        ];
    }

    /** The registration's values for the form. */
    public static function formData(EventRegistration $registration): array
    {
        $people = $registration->peopleList();
        // A paid meal not taken: "No meal".
        $noMeal = $registration->event && EventMeals::isPaid($registration->event) ? EventMeals::NONE : '';
        $values = fn (array $p) => ['name' => $p['name'] ?? '', 'gender' => $p['gender'] ?? '', 'meal' => ($p['meal'] ?? '') ?: $noMeal]
            + self::splitPhone($p['phone'] ?? null)
            + (array) ($p['member_input'] ?? []);
        $you = $people[0] ?? [];
        // The registrant's details when they weren't kept (registered before they were): from their member record.
        $prefill = [];
        if (! empty($you['member']) && empty($you['member_input']) && $registration->user && $registration->event && app()->bound(MembershipDetails::class)) {
            $prefill = array_diff_key(app(MembershipDetails::class)->prefill($registration->event, $registration->user), ['member' => 1]);
        }

        return $values($you) + $prefill + [
            'attend_mode' => $registration->event ? $registration->event->attendModeFor($registration->attend_mode) : EventRegistration::ATTEND_IN_PERSON,
            'email' => $you['email'] ?? $registration->email ?? $registration->user?->email ?? '',
            'member' => (bool) ($you['member'] ?? false),
            'guests' => array_map(fn (array $p) => $values($p) + [
                'age_group' => ($p['age_group'] ?? 'adult') === 'child' ? 'child' : 'adult',
                'relation' => $p['relation'] ?? '',
                'attend_mode' => $registration->attendModeOf($p),
                'member' => (bool) ($p['member'] ?? false),
                'email' => $p['email'] ?? '',
                'member_email' => $p['email'] ?? '',
            ], array_slice($people, 1)),
        ];
    }

    /** The registration's values for the change form (who comes, their passes, the donation). */
    public static function changeFormData(EventRegistration $registration): array
    {
        $data = self::formData($registration);
        $people = $registration->peopleList();
        $data['ticket'] = isset($people[0]['ticket_id']) ? (string) $people[0]['ticket_id'] : '';
        foreach ($data['guests'] as $i => $guest) {
            $data['guests'][$i]['ticket'] = isset($people[$i + 1]['ticket_id']) ? (string) $people[$i + 1]['ticket_id'] : '';
        }
        $data['donation'] = (float) $registration->donation > 0 ? (float) $registration->donation : '';
        // The donation as chosen: one of the suggested amounts, another amount, or none.
        $data['donation_choice'] = EventPaidRegistrar::donationChoiceOf($registration->event, (float) $registration->donation);
        $data['code'] = $registration->order?->discount_code;
        // Days and sessions: the days they chose (none chosen: every day, all ticked).
        if (app(EventSchedule::class)->asksDays($registration->event)) {
            $days = $registration->event->days()->get(['id', 'uid']);
            $chosen = $registration->dayIds();
            $data['days'] = $days->filter(fn ($day) => $chosen === null || in_array((int) $day->id, $chosen, true))
                ->pluck('uid')->values()->all();
        }

        return $data;
    }

    /**
     * Save the corrections. Only the details: the same people, each with their
     * ticket, age group and membership; a member's email kept.
     *
     * @throws ValidationException
     */
    public function update(EventRegistration $registration, array $input, ?Authenticatable $by, bool $admin): EventRegistration
    {
        $event = $registration->event;
        $people = $registration->peopleList();
        $guests = array_values(array_filter((array) ($input['guests'] ?? []), 'is_array'));
        if (count($guests) !== count($people) - 1) {
            throw ValidationException::withMessages(['guests' => 'The guests can\'t be added or removed here.']);
        }

        $codes = Phone::codes();
        $phone = ['string', 'max:25', new MobileNumber];
        // How each person attends: switched on an "In person and online" event (the registrant at
        // the top, each guest on their card), else as it is.
        $registration->setRelation('event', $event);
        $oldModes = $newModes = [];
        foreach ($people as $i => $old) {
            $oldModes[$i] = $registration->attendModeOf($old);
            $chosen = $i === 0 ? ($input['attend_mode'] ?? null) : ($guests[$i - 1]['attend_mode'] ?? null);
            $newModes[$i] = $event->isHybrid() ? $event->attendModeFor($chosen ?? $oldModes[$i]) : $oldModes[$i];
        }
        $mode = $newModes[0];
        // Meals: required for those coming in person (checked per person below).
        $meal = ['nullable', Rule::in([...array_keys(EventRegistration::MEALS), EventMeals::NONE])];
        [$asksMeal, $paidMeal] = [EventMeals::asked($event), EventMeals::isPaid($event)];
        Validator::make($input, [
            'attend_mode' => ['nullable', Rule::in(array_keys(EventRegistration::ATTEND_MODES))],
            'guests.*.attend_mode' => ['nullable', Rule::in(array_keys(EventRegistration::ATTEND_MODES))],
            'name' => ['required', 'string', 'max:255'],
            'phone_code' => ['nullable', Rule::in($codes)],
            'phone' => ['required', ...$phone],
            'gender' => ['required', Rule::in(array_keys(EventRegistration::genders()))],
            'meal' => $meal,
            'guests.*.name' => ['required', 'string', 'max:255'],
            'guests.*.relation' => ['required', Rule::in(array_keys(EventRegistration::relations()))],
            'guests.*.gender' => ['required', Rule::in(array_keys(EventRegistration::genders()))],
            'guests.*.meal' => $meal,
            'guests.*.email' => ['nullable', 'email', 'max:255'],
            'guests.*.phone_code' => ['nullable', Rule::in($codes)],
            'guests.*.phone' => ['nullable', ...$phone],
        ], [
            'guests.*.relation.required' => 'Choose how this guest is related.',
            'guests.*.relation.in' => 'Choose how this guest is related.',
            'meal.required' => 'Choose the meal.',
            'guests.*.meal.required' => 'Choose the meal.',
        ])->validate();

        // Switching how someone attends: only when their ticket is for both ways (the price stays the same),
        // and those newly coming in person need places left.
        $tickets = EventProducts::tickets($event, true);
        $newlyHere = 0;
        foreach ($people as $i => $p) {
            if ($newModes[$i] === $oldModes[$i]) {
                continue;
            }
            $field = $i === 0 ? 'attend_mode' : 'guests.'.($i - 1).'.attend_mode';
            $ticket = collect($tickets)->first(fn ($t) => (int) $t['product']->id === (int) ($p['ticket_product_id'] ?? 0))
                ?? collect($tickets)->first(fn ($t) => $t['name'] === ($p['ticket'] ?? null));
            if ($ticket && ! EventProducts::allows($ticket, $newModes[$i])) {
                throw ValidationException::withMessages([$field => ($p['name'] ?? 'Someone').EventWords::t("'s ticket (").$ticket['name'].') is for '.strtolower(EventProducts::ATTEND_LABELS[$ticket['attend']]).' only: the price would change. '.($admin ? 'Cancel and add the registration again.' : 'Please contact the organisers.')]);
            }
            $newlyHere += $newModes[$i] === EventRegistration::ATTEND_IN_PERSON ? 1 : 0;
        }
        $details = app()->bound(MembershipDetails::class) ? app(MembershipDetails::class) : null;
        $fieldIds = $details ? array_column($details->fields($event), 'id') : [];
        $errors = [];
        $changes = [];
        $updated = [];
        foreach ($people as $i => $old) {
            $p = $i === 0 ? $input : $guests[$i - 1];
            $at = $i === 0 ? '' : 'guests.'.($i - 1).'.';
            $who = $i === 0 ? ($admin ? 'Registrant' : 'You') : 'Guest '.$i;
            $adult = ($old['age_group'] ?? 'adult') !== 'child';
            $new = $old;
            $new['name'] = trim((string) $p['name']);
            $new['gender'] = (string) $p['gender'];
            // Meals are for those coming in person.
            $inPerson = $newModes[$i] === EventRegistration::ATTEND_IN_PERSON;
            $chosen = EventMeals::answer($event, $p['meal'] ?? null, $inPerson);
            if ($asksMeal && ($paidMeal || ! empty($old['meal_price']))) {
                // Paid for (or not taken): veg and non-veg may be switched, nothing added or dropped.
                if (! empty($old['meal']) && $chosen === null) {
                    $inPerson
                        ? $errors[$at.'meal'] = 'This meal is part of the order, so it can\'t be removed here: choose veg or non-veg.'
                        : $errors[$at.'attend_mode'] = 'A paid meal goes with coming in person. Please contact the organisers to change this.';
                } elseif (empty($old['meal']) && $chosen !== null) {
                    $errors[$at.'meal'] = 'A paid meal can\'t be added here. Please contact the organisers.';
                }
            } elseif ($asksMeal && $inPerson && $chosen === null) {
                $errors[$at.'meal'] = 'Choose the meal.';
            }
            // Food switched off since: what they chose stays.
            $new['meal'] = $asksMeal ? $chosen : ($inPerson ? ($old['meal'] ?? null) : null);
            if ($event->isHybrid()) {
                $new['attend_mode'] = $newModes[$i];
            }
            if ($i > 0) {
                $new['relation'] = (string) $p['relation'];
            }
            $number = trim((string) ($p['phone'] ?? ''));
            // A guest's mobile is optional; a member's is needed.
            if ($adult && $i > 0 && $number === '' && ! $admin && ! empty($old['member'])) {
                $errors[$at.'phone'] = 'A member needs their mobile number.';
            }
            $new['phone'] = $number !== '' ? (Phone::format($p['phone_code'] ?? Phone::defaultCode(), $number) ?? trim(($p['phone_code'] ?? Phone::defaultCode()).' '.$number)) : ($adult ? ($old['phone'] ?? null) : null);
            // A member's email stays (the membership is theirs); the registrant's is their account's.
            if ($i > 0 && empty($old['member'])) {
                $email = trim((string) ($p['email'] ?? ''));
                $new['email'] = $email !== '' ? mb_strtolower($email) : null;
            }
            // A member's details, checked by the membership module.
            if (! empty($old['member']) && $details) {
                $entered = array_intersect_key($p, array_flip($fieldIds));
                [$kept, $fieldErrors] = $details->validate($event, $entered);
                foreach ($fieldErrors as $field => $message) {
                    $errors[$at.$field] = $message;
                }
                if (! $fieldErrors) {
                    $new['member_details'] = $kept;
                    $new['member_input'] = $entered;
                }
            }
            $changes = [...$changes, ...self::differences($who, $old, $new)];
            $updated[$i] = $new;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        foreach (array_reverse(array_keys($people)) as $i) {
            if ($newModes[$i] !== $oldModes[$i]) {
                $who = $i === 0 ? ($admin ? 'Registrant' : 'You') : 'Guest '.$i;
                array_unshift($changes, "{$who} attending: ".EventRegistration::ATTEND_MODES[$oldModes[$i]].' → '.EventRegistration::ATTEND_MODES[$newModes[$i]]);
            }
        }
        if ($changes === []) {
            return $registration;
        }

        $onlineBefore = $registration->onlineCount();
        DB::transaction(function () use ($registration, $updated, $people, $changes, $by, $admin, $event, $mode, $newModes, $newlyHere) {
            if ($newlyHere > 0 && ! $admin) {
                $this->assertRoomInPerson($registration, $event, $newlyHere, count(array_filter($newModes, fn ($m) => $m === EventRegistration::ATTEND_IN_PERSON)));
            }
            $you = $updated[0];
            $registration->update([
                'attend_mode' => $event->isHybrid() ? $mode : $registration->attend_mode,
                'online_people' => $event->isHybrid() ? count(array_filter($newModes, fn ($m) => $m === EventRegistration::ATTEND_ONLINE)) : $registration->online_people,
                'name' => $you['name'],
                'phone' => $you['phone'],
                'gender' => $you['gender'],
                'meal' => $you['meal'],
                'veg' => count(array_filter($updated, fn ($p) => ($p['meal'] ?? null) === 'veg')),
                'non_veg' => count(array_filter($updated, fn ($p) => ($p['meal'] ?? null) === 'non_veg')),
            ]);
            $registration->savePeople($updated);
            $registration->recordEdit($changes, $by ? (int) $by->getAuthIdentifier() : null, $by->name ?? null, $admin);
            // An order not paid yet: its lines follow (e.g. the membership is made from them when paid).
            $order = $registration->order;
            if ($order && ! $order->isPaid()) {
                foreach ($order->lines as $line) {
                    $meta = (array) $line->meta;
                    if (($meta['registration'] ?? null) !== $registration->uid) {
                        continue;
                    }
                    foreach ($people as $i => $old) {
                        if (($meta['person'] ?? null) === ($old['name'] ?? null) && ($meta['role'] ?? null) === ($old['role'] ?? null)) {
                            $new = $updated[$i];
                            if (($meta['what'] ?? null) === EventMeals::LINE) {
                                // A paid meal's own line: whose, and which.
                                $line->forceFill(['meta' => ['person' => $new['name'], 'meal' => EventRegistration::MEALS[$new['meal']] ?? $meta['meal'] ?? null] + $meta])->save();
                                break;
                            }
                            $meta = array_filter([
                                ...$meta,
                                'person' => $new['name'],
                                'gender' => EventRegistration::genderLabel($new['gender']) ?: null,
                                'meal' => $new['meal'] ? (EventRegistration::MEALS[$new['meal']] ?? $new['meal']) : null,
                                'attend' => $event->isHybrid() ? EventRegistration::ATTEND_MODES[$newModes[$i]] : ($meta['attend'] ?? null),
                                'relation' => EventRegistration::relationLabel($new['relation'] ?? null) ?: null,
                                'phone' => $new['phone'],
                                'email' => $new['email'] ?? null,
                                'member_details' => isset($meta['member_details']) && ! empty($new['member_details']) ? $new['member_details'] : ($meta['member_details'] ?? null),
                            ], fn ($v) => $v !== null && $v !== '');
                            $line->forceFill(['meta' => $meta])->save();
                            break;
                        }
                    }
                }
            }
            // Seating: someone now joining online gives up their seat; someone now coming gets one.
            try {
                app(EventSeating::class)->sync($registration->setRelation('event', $event));
            } catch (\DomainException $e) {
                throw ValidationException::withMessages(['attend_mode' => $e->getMessage()]);
            }
        });

        $byId = $by ? (int) $by->getAuthIdentifier() : null;
        $fields = EventActivity::personFields($people, $updated);
        EventActivity::registrationChanged($registration, $event, [], $fields, $byId, $admin);
        static::logInfo('Registration details corrected', ['event' => $event->uid, 'registration' => $registration->uid, 'fields' => $fields, 'admin' => $admin, 'by' => $byId]);

        $fresh = $registration->fresh();
        // More of them joining online while confirmed: the link by email.
        if ($fresh->status === EventRegistration::STATUS_REGISTERED && $fresh->setRelation('event', $event)->onlineCount() > $onlineBefore) {
            EventNotifications::joinOnline($fresh);
        }

        return $fresh;
    }

    /**
     * Those switching to in person need places: at the event, and on each day they come (joining
     * online they counted on none). In the transaction: the event is locked, so two people can't
     * both take the last one.
     *
     * @param  int  $coming  how many of the registration come in person now
     *
     * @throws ValidationException under "attend_mode"
     */
    private function assertRoomInPerson(EventRegistration $registration, Event $event, int $newlyHere, int $coming): void
    {
        Event::query()->whereKey($event->id)->lockForUpdate()->value('id');
        $left = $event->seatsLeft();
        if ($left !== null && $left < $newlyHere) {
            throw ValidationException::withMessages(['attend_mode' => $left === 0 ? 'No places are left in person.' : "Only {$left} ".($left === 1 ? 'place is' : 'places are').' left in person.']);
        }
        $schedule = app(EventSchedule::class);
        if (! $schedule->asksDays($event)) {
            return;
        }
        // The days as they are (none chosen: every day).
        $chosen = $registration->dayIds();
        $days = $event->days()->when($chosen, fn ($q) => $q->whereIn('id', $chosen))->pluck('uid')->all();
        try {
            $schedule->chosenDays($event, $days, $coming, $registration);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['attend_mode' => collect($e->errors())->flatten()->first()]);
        }
    }

    /** "+91 98000 00001" → {phone_code: "+91", phone: "98000 00001"}. */
    public static function splitPhone(?string $phone): array
    {
        $phone = trim((string) $phone);
        $codes = Phone::codes();
        usort($codes, fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($codes as $code) {
            if (Str::startsWith($phone, $code.' ')) {
                return ['phone_code' => $code, 'phone' => trim(substr($phone, strlen($code)))];
            }
        }

        return ['phone_code' => Phone::defaultCode(), 'phone' => $phone];
    }

    /** What changed, in words: "Guest 1 meal: Veg → Non-veg". */
    private static function differences(string $who, array $old, array $new): array
    {
        $labels = ['name' => 'name', 'relation' => 'relation', 'phone' => 'mobile', 'gender' => 'gender', 'meal' => 'meal', 'email' => 'email'];
        $show = fn (string $key, $value) => match ($key) {
            'relation' => EventRegistration::relationLabel($value),
            'gender' => EventRegistration::genderLabel($value),
            'meal' => EventRegistration::MEALS[$value] ?? $value,
            default => $value,
        };
        $out = [];
        foreach ($labels as $key => $label) {
            $before = (string) ($old[$key] ?? '');
            $after = (string) ($new[$key] ?? '');
            if ($before !== $after) {
                $out[] = "{$who} {$label}: ".($before === '' ? '—' : $show($key, $before)).' → '.($after === '' ? '—' : $show($key, $after));
            }
        }
        $summary = fn (array $p) => (string) ($p['member_details']['summary'] ?? '');
        if ($summary($old) !== $summary($new)) {
            $out[] = "{$who} details: ".($summary($old) ?: '—').' → '.($summary($new) ?: '—');
        }

        return $out;
    }
}
