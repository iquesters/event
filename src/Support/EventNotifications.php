<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\PublicSite;

/**
 * The messages the event module sends, when iquesters/notifications is
 * installed (without it nothing is sent): a paid registration received
 * (payment due, with until when the places are held where there's a time to
 * book), a registration confirmed with nothing to pay, changed before paying,
 * cancelled because time ran out ("Time's up") and cancelled by the person
 * (where the app turns it on: setting email_on_cancel). Payment
 * confirmations come from the payment module. The wording is the
 * notifications module's template (editable per organisation).
 */
class EventNotifications
{
    private const TYPES = 'Iquesters\Notifications\Support\NotificationTypes';

    private const SENDER = 'Iquesters\Notifications\Notifications';

    public static function available(): bool
    {
        return class_exists(self::TYPES) && class_exists(self::SENDER);
    }

    public static function register(): void
    {
        if (! self::available()) {
            return;
        }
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
        $types = app(self::TYPES);

        $types->register('event.registration.received', [
            'label' => 'Registration received (payment due)',
            'description' => 'Someone registered for a paid event; their order waits for payment.',
            'module' => 'event',
            'variables' => $variables,
            'sample' => $sample,
            'defaults' => ['email' => [
                'subject' => 'Registered for {{event}}: please pay {{reference}}',
                'body' => "Dear {{name}},\n\nThank you for registering for **{{event}}** ({{date}}, {{place}}) for {{people}}.\n\nTo confirm your place, please pay **{{amount}}** for order **{{reference}}** by UPI:\n\n[Pay now]({{pay_url}})\n\n{{deadline}}\n\nAfter paying, send the UTR and a screenshot on the same page; we'll confirm by email.\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ]],
            'whatsapp' => ['text' => "You're booked for {{event}} ({{date}}) for {{people}}. To confirm your place, please pay {{amount}} for order {{reference}}. {{deadline}}", 'link' => '{{pay_url}}'],
        ]);
        $types->register('event.registration.confirmed', [
            'label' => 'Registration confirmed (nothing to pay)',
            'description' => EventWords::t('A registration with nothing to pay (e.g. free tickets, crew added by an admin) is confirmed at once.'),
            'module' => 'event',
            'variables' => $variables,
            'sample' => $sample,
            'defaults' => ['email' => [
                'subject' => 'You\'re registered for {{event}}',
                'body' => "Dear {{name}},\n\nYou're registered for **{{event}}** ({{date}}, {{place}}) for {{people}}. See you there!\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ]],
            'whatsapp' => ['text' => "You're registered for {{event}} ({{date}}, {{place}}) for {{people}}. See you there!", 'link' => '{{event_url}}', 'recommended' => true],
        ]);
        $types->register('event.registration.updated', [
            'label' => 'Registration changed (payment due)',
            'description' => 'Someone changed their registration before paying (added or removed guests, changed someone): the new total and the pay link.',
            'module' => 'event',
            'variables' => $variables + [
                'changes' => 'What changed (e.g. "Added Bina")',
                'previous_amount' => 'The amount before the change',
            ],
            'sample' => $sample + ['changes' => 'Added Bina', 'previous_amount' => '₹1,300'],
            'defaults' => ['email' => [
                'subject' => 'Your registration for {{event}} is updated: please pay {{amount}}',
                'body' => "Dear {{name}},

Your registration for **{{event}}** ({{date}}, {{place}}) is updated. What changed: {{changes}}. It is now for {{people}}.

The amount to pay is now **{{amount}}** (it was {{previous_amount}}) for order **{{reference}}**. Please use this amount, not the one in our earlier email.

[Pay now]({{pay_url}})

{{deadline}}

After paying, send the UTR and a screenshot on the same page; we'll confirm by email.

[See the event]({{event_url}})

{{organisation}}",
            ]],
            'whatsapp' => ['text' => 'Your registration for {{event}} is updated ({{changes}}). The amount to pay is now {{amount}} for order {{reference}}. {{deadline}}', 'link' => '{{pay_url}}'],
        ]);
        $types->register('event.registration.expired', [
            'label' => 'Time\'s up (not paid in time)',
            'description' => 'Where bookings have a time limit: the payment didn\'t come in time, so the registration is cancelled and its places are free again.',
            'module' => 'event',
            'variables' => array_diff_key($variables, array_flip(['pay_url', 'deadline'])),
            'sample' => array_diff_key($sample, array_flip(['pay_url', 'deadline'])),
            'defaults' => ['email' => [
                'subject' => 'Time\'s up for {{event}}: your places went back',
                'body' => "Dear {{name}},\n\nTime's up! We held your spot for **{{event}}** ({{date}}, {{place}}), but the payment for order **{{reference}}** didn't come through in time, so your places went back up for grabs.\n\nStill want in? Book again while places last:\n\n[Book again]({{event_url}})\n\nAlready paid? Send the organisers your reference **{{reference}}** and they'll look into it.\n\n{{organisation}}",
            ]],
            'whatsapp' => ['text' => "Time's up! The payment for {{event}} (order {{reference}}) didn't come through in time, so your places went back. Still want in? Book again while places last.", 'link' => '{{event_url}}', 'recommended' => true],
        ]);
        $who = ['name', 'organisation', 'event', 'date', 'place', 'people', 'event_url'];
        $types->register('event.registration.cancelled', [
            'label' => 'Registration cancelled (by the person)',
            'description' => 'Someone cancelled their own registration: it is cancelled and their places are free for others.',
            'module' => 'event',
            'variables' => array_intersect_key($variables, array_flip($who)),
            'sample' => array_intersect_key($sample, array_flip($who)),
            'defaults' => ['email' => [
                'subject' => 'Your registration for {{event}} is cancelled',
                'body' => "Dear {{name}},\n\nAs you asked, your registration for **{{event}}** ({{date}}, {{place}}) is cancelled, and your places are free for others now.\n\nChanged your mind? You're welcome back while places last:\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ]],
            'whatsapp' => ['text' => "As you asked, your registration for {{event}} ({{date}}) is cancelled and your places are free for others. You're welcome back while places last.", 'link' => '{{event_url}}'],
        ]);
        $types->register('event.online.join', [
            'label' => 'Joining online: the link',
            'description' => 'Someone joining online is confirmed (paid, or nothing to pay): the link to join. Only they get it; it is not on the event page.',
            'module' => 'event',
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
            'defaults' => ['email' => [
                'subject' => 'Your link to join {{event}} online',
                'body' => "Dear {{name}},\n\nYou're registered for **{{event}}** ({{date}}): {{people}} joining online.\n\n[Join online]({{online_url}})\n\nThe link: {{online_url}}\n\nPlease keep it to yourself. It also stays on the event page while you're signed in.\n\n[See the event]({{event_url}})\n\n{{organisation}}",
            ]],
            'whatsapp' => ['text' => "You're registered for {{event}} ({{date}}): {{people}} joining online. Here's your link to join; please keep it to yourself.", 'link' => '{{online_url}}'],
        ]);
    }

    /** Someone joining online is confirmed: their link (only theirs; never on the public page). */
    public static function joinOnline(EventRegistration $registration): void
    {
        if (! self::available()) {
            return;
        }
        $registration->loadMissing(['event.organisation', 'user']);
        $event = $registration->event;
        // Anyone in it joining online (the registrant or a guest): the registrant gets the link.
        if (! $event || ! $registration->anyOnline() || trim((string) $event->online_url) === '') {
            return;
        }
        $people = $registration->onlineCount();

        (self::SENDER)::send('event.online.join', $event->organisation_id, self::recipient($registration), [
            'name' => (string) $registration->displayName(),
            'organisation' => $event->organisation?->name ?? '',
            'event' => $event->title,
            'date' => self::eventDate($event, $registration),
            'people' => $people === 1 ? '1 person' : $people.' people',
            'online_url' => (string) $event->online_url,
            'event_url' => Route::has('events.show') ? PublicSite::route('events.show', $event->uid) : '',
        ], $registration);
    }

    /** After a paid registration: payment due, or confirmed when nothing is to pay. */
    public static function registered(EventRegistration $registration): void
    {
        if (! self::available()) {
            return;
        }
        $registration->loadMissing(['event.organisation', 'order', 'user']);
        $event = $registration->event;
        $order = $registration->order;
        if (! $event || ! $order) {
            return;
        }
        // Confirmed at once (nothing to pay): those joining online get the link; when nobody
        // comes in person, that email is all.
        if ($order->isPaid() && $registration->anyOnline()) {
            self::joinOnline($registration);
            if ($registration->onlineCount() >= 1 + (int) $registration->guests) {
                return;
            }
        }
        (self::SENDER)::send($order->isPaid() ? 'event.registration.confirmed' : 'event.registration.received', $event->organisation_id,
            self::recipient($registration), self::details($registration), $registration);
    }

    /**
     * Changed before paying (Change registration): the new total and the pay link, so the
     * amount in the first email isn't the one they go by. Nothing left to pay: confirmed instead.
     */
    public static function updated(EventRegistration $registration, string $changes, float $previousTotal): void
    {
        if (! self::available()) {
            return;
        }
        $registration->loadMissing(['event.organisation', 'order', 'user']);
        $event = $registration->event;
        $order = $registration->order;
        if (! $event || ! $order) {
            return;
        }
        if ($order->isPaid()) {
            self::registered($registration);

            return;
        }

        (self::SENDER)::send('event.registration.updated', $event->organisation_id, self::recipient($registration), self::details($registration) + [
            'changes' => $changes,
            'previous_amount' => self::money($order->currency, $previousTotal),
        ], $registration);
    }

    /** Time's up: not paid in time, so cancelled and its places free again (EventBooking::expireDue). */
    public static function timeUp(EventRegistration $registration): void
    {
        if (! self::available()) {
            return;
        }
        $registration->loadMissing(['event.organisation', 'order', 'user']);
        if (! $registration->event || ! $registration->order) {
            return;
        }

        (self::SENDER)::send('event.registration.expired', $registration->event->organisation_id,
            self::recipient($registration), self::details($registration), $registration);
    }

    /** They cancelled their own registration: only where the app turns it on (setting email_on_cancel). */
    public static function cancelled(EventRegistration $registration): void
    {
        if (! self::available() || ! ConfProvider::from(Module::EVENT)->email_on_cancel) {
            return;
        }
        $registration->loadMissing(['event.organisation', 'user']);
        if (! $registration->event) {
            return;
        }

        (self::SENDER)::send('event.registration.cancelled', $registration->event->organisation_id,
            self::recipient($registration), self::basics($registration), $registration);
    }

    /** Who gets a registration's messages: the person registering (their mobile for WhatsApp, where the organisation sends it). */
    private static function recipient(EventRegistration $registration): array
    {
        return [
            'email' => $registration->email ?: $registration->user?->email,
            'name' => $registration->displayName(),
            'phone' => $registration->phone,
            'user_id' => $registration->user_id,
        ];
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
        $people = 1 + (int) $registration->guests;

        return [
            'name' => (string) $registration->displayName(),
            'organisation' => $event->organisation?->name ?? '',
            'event' => $event->title,
            'date' => self::eventDate($event, $registration),
            'place' => $registration->attendsOnline() ? 'Online' : trim(implode(', ', array_filter([$event->venue, $event->address]))),
            'people' => $people === 1 ? '1 person' : $people.' people',
            'event_url' => Route::has('events.show') ? PublicSite::route('events.show', $event->uid) : '',
        ];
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
        $preferences = 'Iquesters\UserManagement\Support\TimePreferences';
        $user = $registration?->user;

        return (string) ($user && class_exists($preferences)
            ? LocalTime::as($preferences::forUser($user), $format)
            : LocalTime::as([], $format));
    }
}
