<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Carbon;
use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The time to book (event setting booking_minutes), where places are limited: one clock from
 * the first seat chosen (with no seats to choose, from the details saved) through the details
 * and the payment. Payment details not sent by then (the order still waiting for payment),
 * the registration is cancelled as "Not paid in time" and its seats and places are free.
 * Sent in time, the organisers check them as before; a payment they turn down gives a new
 * time to pay. Unlimited places, or the setting at 0: no clock, nothing runs out.
 */
class EventBooking
{
    use Loggable;

    /** The cancel reason stored (organisers see it in their lists). */
    public const NOT_PAID_IN_TIME = 'Not paid in time';

    /** What the attendee reads when that happened (the API's cancel_note). */
    public const TIME_UP_NOTE = "Time's up! We held your spot, but the payment didn't come through in time, so your places went back up for grabs. Still want in? Book again while places last.";

    /** Their seats' hold ended while they were still registering. */
    public const SEATS_TIME_UP = "Time's up! Your seats were held for a while, but the clock ran out and they're back on the map. Pick them again to carry on, if they're still free.";

    /** The attendee's note for a cancel reason, or null when there is none to add. */
    public static function cancelNote(?string $reason): ?string
    {
        return $reason === self::NOT_PAID_IN_TIME ? self::TIME_UP_NOTE : null;
    }

    public static function minutes(): int
    {
        return max(0, (int) (ConfProvider::from(Module::EVENT)->booking_minutes ?? 0));
    }

    /** How long seats chosen are kept while someone registers: the time to book, else as before. */
    /** The time to book is on (an app set booking_minutes). */
    public static function on(): bool
    {
        return self::minutes() > 0;
    }

    /**
     * The registrant may still change or cancel their unpaid order. With the time to book on:
     * until payment details are sent (an unpaid order is cancelled when the time runs out
     * anyway). Off, as before: until they go on to pay (they may have paid by UPI already).
     */
    public static function open(Order $order): bool
    {
        return self::on() ? $order->status === Order::STATUS_AWAITING_PAYMENT : $order->isChangeable();
    }

    /** Why open() is false for an unpaid order, for the registrant ($what: "changed" or "cancelled"). */
    public static function closedReason(string $what): string
    {
        return self::on()
            ? ($what === 'changed'
                ? 'Your payment details were sent, so this registration can no longer be changed. Please contact the organisers.'
                : 'Your payment details were sent, so the organisers check them first. Please contact them to cancel.')
            : ($what === 'changed'
                ? 'You have gone on to pay, so this registration can no longer be changed. Please contact the organisers.'
                : 'You have gone on to pay, so this registration can\'t be cancelled here. Please contact the organisers.');
    }

    public static function holdMinutes(): int
    {
        return self::minutes() ?: EventSeating::HOLD_MINUTES;
    }

    /** Places can run out here, so a booking has a time: seats to choose, or a places limit. */
    public static function limited(Event $event): bool
    {
        return $event->capacity !== null || app(EventSeating::class)->isOn($event);
    }

    /**
     * When the person's booking runs out, for a registration made now (null: no time). With
     * seats kept for them, the clock started at their first seat; run out already, they choose again.
     *
     * @throws \DomainException when the time to book ran out while they were registering
     */
    public function deadline(Event $event, ?int $userId, bool $withSeats = false): ?Carbon
    {
        $minutes = self::minutes();
        if ($minutes === 0 || ! self::limited($event)) {
            return null;
        }
        if ($userId) {
            $held = fn () => EventPlace::query()->where('event_id', $event->id)->whereNull('registration_id')->where('held_by', $userId);
            $kept = $held()->where('held_until', '>', Deploying::clock())->min('held_until');
            if ($kept) {
                return Carbon::parse($kept);
            }
            // Seats chosen now whose hold ran out while they registered: choose again. An old hold
            // from an earlier visit doesn't stop a registration without seats.
            if ($withSeats && $held()->exists()) {
                throw new \DomainException(self::SEATS_TIME_UP);
            }
        }

        return now()->addMinutes($minutes);
    }

    /** A new time to pay (the organisers turned a payment down): null when there's no clock. */
    public function renewed(EventRegistration $registration): ?Carbon
    {
        $event = $registration->event;
        $minutes = self::minutes();

        return $minutes > 0 && $event && self::limited($event) ? now()->addMinutes($minutes) : null;
    }

    /**
     * Cancel the registrations whose time ran out (all, one event's or one person's): still waiting for
     * payment, no payment details sent. Their seats and places are free again.
     *
     * @return int how many were cancelled
     */
    public function expireDue(?Event $event = null, ?int $userId = null): int
    {
        // The clock stands still while a new version goes live: who waits to pay keeps their place.
        if (Deploying::on()) {
            return 0;
        }
        $due = EventRegistration::query()
            ->where('status', EventRegistration::STATUS_AWAITING_PAYMENT)
            ->whereNotNull('pay_by')->where('pay_by', '<=', now())
            ->when($event, fn ($q) => $q->where('event_id', $event->id))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->with(['order', 'event'])
            ->limit(200)
            ->get();

        $cancelled = 0;
        foreach ($due as $registration) {
            // As it is now: cancelling the ones before it takes a while, and they may have sent their payment.
            $registration = $registration->fresh(['order', 'event']);
            if (! $registration || ! self::isDue($registration)) {
                continue;
            }
            try {
                if (! app(EventPaidRegistrar::class)->cancel($registration, null, self::NOT_PAID_IN_TIME, admin: true)) {
                    continue;
                }
                $cancelled++;
                static::logInfo('Booking ran out', ['registration' => $registration->uid, 'event' => $registration->event?->uid]);
            } catch (\Throwable $e) {
                static::logWarning('Booking ran out, not cancelled', ['registration' => $registration->uid, 'error' => $e->getMessage()]);
            }
        }

        return $cancelled;
    }

    /** Time ran out and nothing was sent to pay (an order paid or being checked is never cancelled here). */
    public static function isDue(EventRegistration $registration): bool
    {
        $order = $registration->order;

        // Nothing for the organisers to check: never paid, or a payment they turned down.
        return $registration->status === EventRegistration::STATUS_AWAITING_PAYMENT
            && $registration->pay_by !== null && $registration->pay_by->lt(Deploying::clock())
            && (! $order || in_array($order->status, [Order::STATUS_AWAITING_PAYMENT, Order::STATUS_REJECTED], true));
    }
}
