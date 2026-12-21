<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Foundation\Application;
use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Services\MoneyHolds;
use Iquesters\Payment\Support\Hold;

/**
 * What people paid online for an event is held until it is over (payment
 * module), so there is money to refund them when it is called off. A cancelled
 * event's stays held.
 */
class EventMoneyHold implements MoneyHold
{
    public static function register(Application $app): void
    {
        $app->tag([self::class], MoneyHold::TAG);
        // Moved or cancelled: its money follows.
        Event::saved(function (Event $event) use ($app) {
            if (! $event->wasRecentlyCreated && $event->wasChanged(['starts_at', 'ends_at', 'status'])) {
                $app->make(MoneyHolds::class)->refresh(Order::query()
                    ->where('ref_type', EventRegistration::ORDER_REF)
                    ->whereIn('ref_id', EventRegistration::query()->where('event_id', $event->id)->select('id'))
                    ->pluck('id'));
            }
        });
    }

    public function holdFor(Order $order): ?Hold
    {
        if ($order->ref_type !== EventRegistration::ORDER_REF) {
            return null;
        }
        $event = EventRegistration::query()->with('event')->find($order->ref_id)?->event;

        return match (true) {
            $event === null => null,
            $event->status === Event::STATUS_CANCELLED => Hold::withNoEnd(),
            default => Hold::until($event->overAt()),
        };
    }
}
