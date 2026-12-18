<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;

/**
 * What a registrant may still do with their registration, by the same rules as the
 * website's event page: cancel it, change who comes (paid, before going on to pay),
 * correct their details (until registration closes), give feedback (after the start).
 */
class RegistrationActions
{
    /** @return array{may_cancel: bool, may_change: bool, may_edit: bool, feedback: array{open: bool, reason: ?string}} */
    public static function for(Authenticatable $user, EventRegistration $registration): array
    {
        $event = $registration->event;
        $registration->setRelation('event', $event);
        $reason = app(EventFeedback::class)->closedReason($user, $event);

        return [
            'may_cancel' => self::mayCancel($registration),
            'may_change' => $event->is_paid && EventPaidRegistrar::mayChange($registration),
            'may_edit' => EventRegistrationEditor::mayEdit($user, $registration),
            // Not offered at all when the event has no feedback (or it isn't on yet): reason says why.
            'feedback' => ['open' => $reason === null, 'reason' => $reason],
        ];
    }

    /**
     * Before the event, while it's on, and not once paid (the organisers refund); unpaid, while
     * EventBooking::open(): with the time to book on, until the payment details are sent; off,
     * until they go on to pay (they may have paid by UPI already).
     */
    public static function mayCancel(EventRegistration $registration): bool
    {
        $event = $registration->event;
        $order = $registration->order;

        return $registration->isActive()
            && ! $event->isPast()
            && $event->status !== Event::STATUS_CANCELLED
            && ! ($order && $order->isPaid() && (float) $order->total > 0)
            && ! ($order && ! $order->isPaid() && ! EventBooking::open($order));
    }
}
