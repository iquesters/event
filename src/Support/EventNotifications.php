<?php

namespace Iquesters\Event\Support;

use Generator;
use Illuminate\Support\Facades\Route;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\PublicSite;

/**
 * The messages of the event module (foundation Support\Messages), each sent on its hook by
 * iquesters/notifications; without it nothing is sent. Payment confirmations come from the
 * payment module. The wording is the notifications module's template (editable per
 * organisation); these are the defaults. The hooks (foundation Support\Hook) and what they carry:
 *
 *   event.registration.made       someone registered for a paid event
 *   event.registration.changed    … changed it before paying: changes (in words), previous_total
 *   event.registration.online     confirmed, and someone in it joins online
 *   event.registration.cancelled  by: person, organiser, order (an admin cancelled its order), time
 *                                 (not paid in time), deletion (of their account) or system
 *   event.cancelled               a published event that isn't over
 *   event.moved                   the same, to another date or place: old (the columns as they were)
 *   event.reminder                a published event starts soon (Console\SendReminders), or an organiser
 *                                 sends the reminder (EventReminder)
 *   event.agenda_session.cancelled       a session of the event: session (its uid, title and starts_at)
 *   event.crew.added              someone was added to an event's crew: contact (the email or mobile the admin typed)
 */
class EventNotifications
{
    public static function register(): void
    {
        $variables = [
            'name' => 'Name of the person registering',
            'organisation' => 'Organisation',
            'event' => 'Event',
            'date' => 'Date and time',
            'place' => 'Venue (or "Online")',
            'people' => 'How many people',
            'reference' => 'Order number',
            'amount' => 'Amount',
            'event_url' => 'Event page link',
            'pay_url' => 'Pay page link',
            'deadline' => 'Where there\'s a time to book: until when the places are held (a sentence; empty otherwise)',
        ];
        $sample = [
            'name' => 'Rahul Sen', 'organisation' => 'Riverside Alumni Association', 'event' => 'Annual Alumni Meet',
            'date' => 'Sat, 3 Jan 2027, 10:00 AM', 'place' => 'School Auditorium', 'people' => '4 people',
            'reference' => 'ORD-0001', 'amount' => '₹1,900', 'event_url' => url('/events/01ABCDEFGHJKMNPQRSTVWXYZ00'), 'pay_url' => url('/pay/01ABCDEFGHJKMNPQRSTVWXYZ00'),
            'deadline' => 'Your places are on hold until **6:15 PM IST**: pay before then, or they go back to everyone else.',
        ];
        // To the person registering.
        $aboutRegistration = [
            'to' => fn (EventRegistration $registration) => self::person($registration),
            'organisation' => fn (EventRegistration $registration) => $registration->event->organisation_id,
            'module' => 'event',
        ];

        Messages::declare('event.registration.received', [
            'on' => 'event.registration.made',
            'when' => fn (EventRegistration $registration) => self::hasOrder($registration) && ! $registration->order->isPaid(),
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => self::details($registration),
            'label' => 'Registration received (payment due)',
            'description' => 'Someone registered for a paid event; their order waits for payment.',
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'Registered for {{event}}: please pay {{reference}}',
                'body' => "Dear {{name}},\n\nThank you for registering for **{{event}}** ({{date}}, {{place}}) for {{people}}.\n\nTo confirm your place, please pay **{{amount}}** for order **{{reference}}** by UPI:\n\n[Pay now]({{pay_url}})\n\n{{deadline}}\n\nAfter paying, send the UTR and a screenshot on the same page; we'll confirm by email.\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => "You're booked for {{event}} ({{date}}) for {{people}}. To confirm your place, please pay {{amount}} for order {{reference}}. {{deadline}}", 'link' => '{{pay_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('event.registration.confirmed', [
            'on' => ['event.registration.made', 'event.registration.changed'],
            // Nobody comes in person: the email with the link to join is all.
            'when' => fn (EventRegistration $registration) => self::hasOrder($registration) && $registration->order->isPaid()
                && $registration->onlineCount() < 1 + (int) $registration->guests,
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => self::details($registration),
            'label' => 'Registration confirmed (nothing to pay)',
            'description' => EventWords::t('A registration with nothing to pay (e.g. free tickets, crew added by an admin) is confirmed at once.'),
            'variables' => $variables,
            'sample' => $sample,
            'email' => [
                'subject' => 'You\'re registered for {{event}}',
                'body' => "Dear {{name}},\n\nYou're registered for **{{event}}** ({{date}}, {{place}}) for {{people}}. See you there!\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => "You're registered for {{event}} ({{date}}, {{place}}) for {{people}}. See you there!", 'link' => '{{event_url}}'],
            'recommended' => ['email', 'whatsapp'],
        ]);
        // The new total and the pay link, so the amount in the first email isn't the one they go by.
        Messages::declare('event.registration.updated', [
            'on' => 'event.registration.changed',
            'when' => fn (EventRegistration $registration) => self::hasOrder($registration) && ! $registration->order->isPaid(),
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration, array $data) => self::details($registration) + [
                'changes' => $data['changes'],
                'previous_amount' => self::money($registration->order->currency, $data['previous_total']),
            ],
            'label' => 'Registration changed (payment due)',
            'description' => 'Someone changed their registration before paying (added or removed guests, changed someone): the new total and the pay link.',
            'variables' => $variables + [
                'changes' => 'What changed (e.g. "Added Bina")',
                'previous_amount' => 'The amount before the change',
            ],
            'sample' => $sample + ['changes' => 'Added Bina', 'previous_amount' => '₹1,300'],
            'email' => [
                'subject' => 'Your registration for {{event}} is updated: please pay {{amount}}',
                'body' => "Dear {{name}},

Your registration for **{{event}}** ({{date}}, {{place}}) is updated. What changed: {{changes}}. It is now for {{people}}.

The amount to pay is now **{{amount}}** (it was {{previous_amount}}) for order **{{reference}}**. Please use this amount, not the one in our earlier email.

[Pay now]({{pay_url}})

{{deadline}}

After paying, send the UTR and a screenshot on the same page; we'll confirm by email.

[See the event]({{event_url}})

{{organisation}}",
            ],
            'short' => ['text' => 'Your registration for {{event}} is updated ({{changes}}). The amount to pay is now {{amount}} for order {{reference}}. {{deadline}}', 'link' => '{{pay_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('event.registration.expired', [
            'on' => 'event.registration.cancelled',
            'when' => fn (EventRegistration $registration, array $data) => $data['by'] === 'time' && self::hasOrder($registration),
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => self::details($registration),
            'label' => 'Time\'s up (not paid in time)',
            'description' => 'Where bookings have a time limit: the payment didn\'t come in time, so the registration is cancelled and its places are free again.',
            'variables' => array_diff_key($variables, array_flip(['pay_url', 'deadline'])),
            'sample' => array_diff_key($sample, array_flip(['pay_url', 'deadline'])),
            'email' => [
                'subject' => 'Time\'s up for {{event}}: your places went back',
                'body' => "Dear {{name}},\n\nTime's up! We held your spot for **{{event}}** ({{date}}, {{place}}), but the payment for order **{{reference}}** didn't come through in time, so your places went back up for grabs.\n\nStill want in? Book again while places last:\n\n[Book again]({{event_url}})\n\nAlready paid? Send the organisers your reference **{{reference}}** and they'll look into it.\n\n{{organisation}}",
            ],
            'short' => ['text' => "Time's up! The payment for {{event}} (order {{reference}}) didn't come through in time, so your places went back. Still want in? Book again while places last.", 'link' => '{{event_url}}'],
            'recommended' => ['email', 'whatsapp'],
        ]);
        $who = array_flip(['name', 'organisation', 'event', 'date', 'place', 'people', 'event_url']);
        $basics = ['variables' => array_intersect_key($variables, $who), 'sample' => array_intersect_key($sample, $who)];
        Messages::declare('event.registration.cancelled', [
            'on' => 'event.registration.cancelled',
            'when' => fn (EventRegistration $registration, array $data) => $data['by'] === 'person' && $registration->event,
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => self::basics($registration),
            'label' => 'Registration cancelled (by the person)',
            'description' => 'Someone cancelled their own registration: it is cancelled and their places are free for others.',
            ...$basics,
            'email' => [
                'subject' => 'Your registration for {{event}} is cancelled',
                'body' => "Dear {{name}},\n\nAs you asked, your registration for **{{event}}** ({{date}}, {{place}}) is cancelled, and your places are free for others now.\n\nChanged your mind? You're welcome back while places last:\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => "As you asked, your registration for {{event}} ({{date}}) is cancelled and your places are free for others. You're welcome back while places last.", 'link' => '{{event_url}}'],
            // An organisation switches it on; where the app had the setting email_on_cancel on, it is on (migration 2026_12_28_000005).
            'default' => [],
        ]);
        Messages::declare('event.registration.cancelled_by_organiser', [
            'on' => 'event.registration.cancelled',
            // Not once the event itself is cancelled (they are told that) or over.
            'when' => fn (EventRegistration $registration, array $data) => in_array($data['by'], ['organiser', 'order'], true)
                && $registration->event && $registration->event->status !== Event::STATUS_CANCELLED && ! $registration->event->isPast(),
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => self::basics($registration),
            'label' => 'Registration cancelled (by the organiser)',
            'description' => 'An organiser cancelled someone\'s registration.',
            ...$basics,
            'email' => [
                'subject' => 'Your registration for {{event}} is cancelled',
                'body' => "Dear {{name}},\n\nThe organisers cancelled your registration for **{{event}}** ({{date}}). If you have a question, please contact {{organisation}}.\n\n{{organisation}}",
            ],
            'short' => ['text' => 'The organisers cancelled your registration for {{event}} ({{date}}). If you have a question, please contact {{organisation}}.', 'link' => '{{event_url}}'],
            'recommended' => ['email'],
        ]);
        // Anyone in it joining online (the registrant or a guest): the registrant gets the link. It is never on the public page.
        Messages::declare('event.online.join', [
            'on' => 'event.registration.online',
            'when' => fn (EventRegistration $registration) => $registration->event && $registration->anyOnline() && trim((string) $registration->event->online_url) !== '',
            ...$aboutRegistration,
            'values' => fn (EventRegistration $registration) => [
                'people' => self::people($registration->onlineCount()),
                'online_url' => (string) $registration->event->online_url,
            ] + array_diff_key(self::basics($registration), ['place' => 1]),
            'label' => 'Joining online: the link',
            'description' => 'Someone joining online is confirmed (paid, or nothing to pay): the link to join. Only they get it; it is not on the event page.',
            'variables' => [
                'name' => 'Name of the person registering',
                'organisation' => 'Organisation',
                'event' => 'Event',
                'date' => 'Date and time',
                'people' => 'How many join online',
                'online_url' => 'The link to join',
                'event_url' => 'Event page link',
            ],
            'sample' => ['online_url' => 'https://meet.google.com/abc-defg-hij'] + array_intersect_key($sample, array_flip(['name', 'organisation', 'event', 'date', 'people', 'event_url'])),
            'email' => [
                'subject' => 'Your link to join {{event}} online',
                'body' => "Dear {{name}},\n\nYou're registered for **{{event}}** ({{date}}): {{people}} joining online.\n\n[Join online]({{online_url}})\n\nThe link: {{online_url}}\n\nPlease keep it to yourself. It also stays on the event page while you're signed in.\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ],
            'short' => ['text' => "You're registered for {{event}} ({{date}}): {{people}} joining online. Here's your link to join; please keep it to yourself.", 'link' => '{{online_url}}'],
            'recommended' => ['email'],
        ]);

        // To everyone registered: one person after another, with their registration.
        $aboutEvent = [
            'everyone' => true,
            'to' => fn (Event $event) => self::everyone($event),
            'values' => fn (Event $event, array $data, array $person) => self::basics($person['registration']),
            'module' => 'event',
            ...$basics,
        ];
        Messages::declare('event.cancelled', [
            'on' => 'event.cancelled',
            ...$aboutEvent,
            'label' => 'Event cancelled',
            'description' => 'The event is cancelled: everyone registered is told.',
            'email' => [
                'subject' => '{{event}} is cancelled',
                'body' => "Dear {{name}},\n\n**{{event}}** ({{date}}) is cancelled. If you have a question, please contact {{organisation}}.\n\n{{organisation}}",
            ],
            'short' => ['text' => '{{event}} ({{date}}) is cancelled. If you have a question, please contact {{organisation}}.', 'link' => '{{event_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('event.moved', [
            'on' => 'event.moved',
            ...$aboutEvent,
            // Not who joins online when only the venue changed.
            'to' => fn (Event $event, array $data) => self::everyone($event, fn (EventRegistration $registration) => array_values(self::before($event, $data, $registration))
                !== [self::eventDate($event, $registration), self::place($event, $registration)]),
            'values' => fn (Event $event, array $data, array $person) => self::basics($person['registration']) + self::before($event, $data, $person['registration']),
            'label' => 'Event moved (date or place)',
            'description' => 'The date or the place of the event changed: everyone registered is told.',
            'variables' => $basics['variables'] + ['old_date' => 'Date and time before the change', 'old_place' => 'Venue before the change (or "Online")'],
            'sample' => $basics['sample'] + ['old_date' => 'Sat, 26 Dec 2026, 10:00 AM', 'old_place' => 'Town Hall'],
            'email' => [
                'subject' => '{{event}} has changed',
                'body' => "Dear {{name}},\n\n**{{event}}** is now on **{{date}}** at {{place}}. It was on {{old_date}} at {{old_place}}.\n\n{{organisation}}",
            ],
            'short' => ['text' => '{{event}} is now on {{date}} at {{place}}. It was on {{old_date}} at {{old_place}}.', 'link' => '{{event_url}}'],
            'recommended' => ['email'],
        ]);
        Messages::declare('event.reminder', [
            'on' => 'event.reminder',
            ...$aboutEvent,
            'label' => 'Reminder before the event',
            'description' => 'The event starts soon: everyone registered is reminded.',
            'default' => [],
            'email' => [
                'subject' => '{{event}} is coming up',
                'body' => "Dear {{name}},\n\n**{{event}}** starts on {{date}} at {{place}}.\n\n{{organisation}}",
            ],
            'short' => ['text' => '{{event}} starts on {{date}} at {{place}}.', 'link' => '{{event_url}}'],
        ]);
        Messages::declare(EventMessage::MESSAGE, [
            'on' => EventMessage::MESSAGE,
            ...$aboutEvent,
            // To everyone or to some of them, by the channels chosen (EventMessage::send()); a test
            // to the organiser alone (test()), with the first registration for what it says about the event.
            'to' => function (Event $event, array $data) {
                foreach (self::everyone($event, ids: $data['registrations']) as $person) {
                    yield ['channels' => $data['channels']] + ($data['test'] ?? []) + $person;
                    if (isset($data['test'])) {
                        return;
                    }
                }
            },
            'values' => fn (Event $event, array $data, array $person) => ['name' => (string) $person['name'], 'subject' => $data['subject'], 'message' => $data['message']] + self::basics($person['registration']),
            'label' => 'Message from the organiser',
            'description' => 'An organiser writes to the people registered (Attendees, Send message). What it says about the event is always in it.',
            'variables' => $basics['variables'] + ['subject' => 'Subject the organiser wrote', 'message' => 'Message the organiser wrote'],
            'sample' => $basics['sample'] + ['subject' => 'See you tomorrow', 'message' => 'Be ready for tomorrow! Please bring your pass.'],
            // Each time the organiser chooses; WhatsApp only where the organisation uses it.
            'default' => ['email', 'whatsapp'],
            // Its wording isn't the organisations' to change, so the event is always named in it.
            'platform' => true,
            'email' => [
                'subject' => '{{subject}}',
                'body' => "Dear {{name}},\n\n{{message|formatted}}\n\n**{{event}}**\n\n- {{date}}\n- {{place}}\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ],
            // The event in the first line, so the organiser's text starts on a new one.
            'short' => ['from' => '{{organisation}} about {{event}} ({{date}})', 'text' => '{{message}}', 'link' => '{{event_url}}'],
        ]);
        Messages::declare('event.agenda_session.cancelled', [
            'on' => 'event.agenda_session.cancelled',
            ...$aboutEvent,
            'when' => fn (Event $event) => $event->status === Event::STATUS_PUBLISHED,
            'values' => fn (Event $event, array $data, array $person) => self::basics($person['registration']) + [
                'session' => $data['session']['title'],
                'time' => self::inTheirZone($person['registration'], fn () => LocalTime::at($data['session']['starts_at'])->format(LocalTime::style('daytime').' T')),
            ],
            'label' => 'Session cancelled',
            'description' => 'A session of the agenda is cancelled: everyone registered for the event is told.',
            'variables' => $basics['variables'] + ['session' => 'Session', 'time' => 'Date and time of the session'],
            'sample' => $basics['sample'] + ['session' => 'Panel discussion', 'time' => 'Sat, 3 Jan 2027, 11:30 AM'],
            'default' => [],
            'email' => [
                'subject' => '{{session}} is cancelled',
                'body' => "Dear {{name}},\n\n**{{session}}** ({{time}}) at {{event}} is cancelled.\n\n{{organisation}}",
            ],
            'short' => ['text' => '{{session}} ({{time}}) at {{event}} is cancelled.', 'link' => '{{event_url}}'],
        ]);

        self::crew();
    }

    /** The invitation to an event's crew, with the link to their dashboard. */
    private static function crew(): void
    {
        Messages::declare('event.crew.added', [
            'on' => 'event.crew.added',
            // Only to the address the admin typed: they see where a message went, and the account may have another one.
            'to' => fn (EventCrewMember $member, array $data) => [
                'email' => EventCrewRules::isEmail($data['contact']) ? $member->user->email : null,
                'phone' => EventCrewRules::isEmail($data['contact']) ? null : $member->user->phone,
                'name' => $member->user->name,
                'user_id' => $member->user_id,
            ],
            'organisation' => fn (EventCrewMember $member) => $member->event->organisation_id,
            'values' => fn (EventCrewMember $member, array $data) => [
                'name' => (string) $member->user->name,
                'organisation' => $member->event->organisation?->name ?? '',
                'event' => $member->event->title,
                // Someone new has no time zone yet: the organiser's, who adds them.
                'date' => self::inZoneOf($member->user, fn () => $member->event->localStart()->format(LocalTime::style('daytime').' T'), LocalTime::zone()),
                'place' => $member->event->place(),
                'duties' => EventCrew::inWords($member->duties->pluck('duty')->all()),
                'address' => (string) (EventCrewRules::isEmail($data['contact']) ? $member->user->email : $member->user->phone),
                'crew_url' => route('events.crew.show', $member->event->uid),
            ],
            'module' => 'event',
            'label' => 'Invitation to the crew',
            'description' => 'An organiser added someone to an event\'s crew: what they do there, and the link to their crew dashboard.',
            'variables' => [
                'name' => 'Name of the crew member',
                'organisation' => 'Organisation',
                'event' => 'Event',
                'date' => 'Date and time',
                'place' => 'Venue (or "Online")',
                'duties' => 'What they do there',
                'address' => 'The email or mobile number they sign in with',
                'crew_url' => 'Crew dashboard link',
            ],
            'sample' => [
                'name' => 'Ravi Kumar', 'organisation' => 'Riverside Alumni Association', 'event' => 'Annual Alumni Meet',
                'date' => 'Sat, 3 Jan 2027, 10:00 AM', 'place' => 'School Auditorium', 'duties' => 'Check-in, Food',
                'address' => 'ravi@example.com', 'crew_url' => url('/events/crew/01ABCDEFGHJKMNPQRSTVWXYZ00'),
            ],
            'email' => [
                'subject' => "You're invited to the crew of {{event}}",
                'body' => "Dear {{name}},\n\n{{organisation}} invites you to the crew of **{{event}}** ({{date}}, {{place}}). Your duties: {{duties}}.\n\n[Open your crew dashboard]({{crew_url}})\n\nSign in with **{{address}}**. We'll send you a code.\n\n{{organisation}}",
            ],
            'short' => ['text' => "You're invited to the crew of {{event}} ({{date}}). Your duties: {{duties}}. Sign in with {{address}}.", 'link' => '{{crew_url}}'],
            'recommended' => ['email'],
        ]);
    }

    /** Who gets a registration's messages: the person registering (their mobile for WhatsApp, where the organisation sends it). */
    private static function person(EventRegistration $registration): array
    {
        return [
            'email' => $registration->email ?: $registration->user?->email,
            'name' => $registration->displayName(),
            'phone' => $registration->phone,
            'user_id' => $registration->user_id,
        ];
    }

    /**
     * Everyone with a place at the event (confirmed or still to pay): one person for each
     * registration, read 100 at a time.
     *
     * @param  ?callable(EventRegistration): bool  $only
     * @param  int[]|null  $ids  only these registrations
     * @return Generator<int, array<string, mixed>>
     */
    public static function everyone(Event $event, ?callable $only = null, ?array $ids = null): Generator
    {
        $registrations = $event->registrations()->whereIn('status', EventRegistration::ACTIVE_STATUSES)->when($ids !== null, fn ($q) => $q->whereKey($ids));
        foreach ($registrations->with('user')->lazyById(100) as $registration) {
            $registration->setRelation('event', $event);
            if (! $only || $only($registration)) {
                yield self::person($registration) + ['registration' => $registration];
            }
        }
    }

    /** A paid registration (a free one has no order). */
    private static function hasOrder(EventRegistration $registration): bool
    {
        return $registration->event && $registration->order;
    }

    private static function money(?string $currency, float $amount): string
    {
        return (($currency ?: 'INR') === 'INR' ? '₹' : $currency.' ').number_format($amount, 2);
    }

    /** A registration's email variables (event, people, order, links). */
    private static function details(EventRegistration $registration): array
    {
        $order = $registration->order;

        return self::basics($registration) + [
            'reference' => $order->reference,
            'amount' => self::money($order->currency, (float) $order->total),
            'pay_url' => Route::has('payment.pay') ? route('payment.pay', $order->uid) : '',
            'deadline' => self::deadline($registration),
        ];
    }

    /** The event and the people (no order: also for a free registration). */
    private static function basics(EventRegistration $registration): array
    {
        $event = $registration->event;

        return [
            'name' => (string) $registration->displayName(),
            'organisation' => $event->organisation?->name ?? '',
            'event' => $event->title,
            'date' => self::eventDate($event, $registration),
            'place' => self::place($event, $registration),
            'people' => self::people(1 + (int) $registration->guests),
            'event_url' => Route::has('events.show') ? PublicSite::route('events.show', $event->uid) : '',
        ];
    }

    private static function people(int $count): string
    {
        return $count === 1 ? '1 person' : $count.' people';
    }

    /** Where they come: "Online", or the venue. */
    private static function place(Event $event, EventRegistration $registration): string
    {
        return $event->attendModeFor($registration->attend_mode) === EventRegistration::ATTEND_ONLINE ? 'Online' : $event->place();
    }

    /**
     * When and where it was before it moved.
     *
     * @return array{old_date: string, old_place: string}
     */
    private static function before(Event $event, array $data, EventRegistration $registration): array
    {
        $old = (clone $event)->forceFill($data['old']);

        return ['old_date' => self::eventDate($old, $registration), 'old_place' => self::place($old, $registration)];
    }

    /**
     * Where there's a time to book and it is still running: until when the places are held,
     * in the person's own time zone. Empty otherwise (the email then reads as before).
     */
    private static function deadline(EventRegistration $registration): string
    {
        $payBy = $registration->pay_by;
        if (! $payBy || $payBy->isPast() || $registration->status !== EventRegistration::STATUS_AWAITING_PAYMENT) {
            return '';
        }
        $time = self::inTheirZone($registration, fn () => LocalTime::at($payBy)->format(LocalTime::style('time').' T'));

        return "Your places are on hold until **{$time}**: pay before then, or they go back to everyone else.";
    }

    /**
     * The event's start for an email: in the recipient's own time zone and format
     * (their choice in Settings, else their device at their last sign-in), with
     * the zone's short name, e.g. "Sun, 3 Jan 2027 · 6:00 PM IST".
     */
    private static function eventDate(Event $event, ?EventRegistration $registration): string
    {
        if (! $event->starts_at) {
            return '';
        }

        return self::inTheirZone($registration, fn () => $event->localStart()->format(LocalTime::style('daytime').' T'));
    }

    /** Run a formatting in the recipient's own time zone and format (see eventDate). */
    private static function inTheirZone(?EventRegistration $registration, callable $format): string
    {
        return self::inZoneOf($registration?->user, $format);
    }

    /** The same for an account. $orElse: the time zone when theirs isn't known (they never signed in). */
    private static function inZoneOf(?object $user, callable $format, ?string $orElse = null): string
    {
        $preferences = 'Iquesters\UserManagement\Support\TimePreferences';
        $theirs = $user && class_exists($preferences) ? array_filter($preferences::forUser($user)) : [];

        return (string) LocalTime::as($theirs + array_filter(['detected_timezone' => $orElse]), $format);
    }
}
