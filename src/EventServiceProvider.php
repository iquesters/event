<?php

namespace Iquesters\Event;

use Iquesters\Foundation\Support\PublicSite;
use Illuminate\Support\Facades\Event as Events;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Event\Support\EventMoneyHold;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;

class EventServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command and the conf are
    // auto-detected by BaseServiceProvider.

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        \Iquesters\Foundation\Support\Uid::acceptLegacyFor('Iquesters\\Event\\Http\\Controllers');

        // Deleting or merging accounts (foundation AccountLifecycle): paid upcoming registrations
        // wait, registrations kept as "Deleted user", or moved (both kept when in one event).
        \Iquesters\Event\Support\AccountData::register();

        // Once after updating: older events' times (typed in local time) to UTC.
        if ($this->app->runningInConsole()) {
            $this->commands([\Iquesters\Event\Console\TimesToUtc::class]);
        }

        // Its messages (registration received / confirmed), when notifications is installed.
        \Iquesters\Event\Support\EventNotifications::register();

        // The Attendees list's rows (resources/views/records/attendee/summary): only with
        // iquesters/user-interface, which renders them.
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $this->app->make($registry)->register(\Iquesters\Event\Support\EventTables::ATTENDEE_ROW, 'event::records.attendee.summary', 'summary', 'Attendee (name, status badge, order, people)');
        }

        // The pay page's "Change registration" (before going on to pay): back to the event page, the change form open.
        if (class_exists(\Iquesters\Payment\Support\OrderChangeLinks::class)) {
            \Iquesters\Payment\Support\OrderChangeLinks::register(\Iquesters\Event\Models\EventRegistration::ORDER_REF, function ($order) {
                $registration = \Iquesters\Event\Models\EventRegistration::query()->with('event:id,uid')->find($order->ref_id);

                return $registration?->event ? PublicSite::route('events.show', ['uid' => $registration->event->uid, 'change' => 1]).'#change-registration' : null;
            }, 'Change registration');
        }

        // A paid registration follows its order: under review, confirmed (paid), back to awaiting payment (rejected), cancelled.
        if (class_exists(OrderStatusChanged::class)) {
            Events::listen(OrderStatusChanged::class, fn (OrderStatusChanged $e) => EventPaidRegistrar::syncFromOrder($e->order));
        }

        // Its orders' online money is held until the event is over (payment module, if installed).
        // Looked for here: without that module the class itself can't be loaded.
        if (interface_exists(\Iquesters\Payment\Contracts\MoneyHold::class)) {
            EventMoneyHold::register($this->app);
        }

        // The organisation's public page (/o/{uid}): its public events: Upcoming and Past tabs (up to 6 each).
        if (class_exists(\Iquesters\Organisation\Support\PublicPage::class)) {
            app(\Iquesters\Organisation\Support\PublicPage::class)->section('events', function ($organisation) {
                $public = fn () => \Iquesters\Event\Models\Event::query()
                    ->with('organisation')
                    ->where('organisation_id', $organisation->id)
                    ->where('visibility', \Iquesters\Event\Models\Event::VISIBILITY_PUBLIC)
                    ->whereNotIn('status', [\Iquesters\Event\Models\Event::STATUS_DRAFT, \Iquesters\Event\Models\Event::STATUS_CANCELLED]);
                $upcoming = $public()->upcoming()->orderBy('starts_at')->limit(6)->get();
                $past = $public()->whereNotIn('id', $upcoming->pluck('id'))->where('starts_at', '<', now())->orderByDesc('starts_at')->limit(10)->get()
                    ->filter(fn ($event) => $event->isPast())->take(6)->values();
                if ($upcoming->isEmpty() && $past->isEmpty()) {
                    return null;
                }

                return view('event::public.organisation-events', ['upcoming' => $upcoming, 'past' => $past])->render();
            }, 20);
        }

        // A product of the organisation changes (e.g. a donation or a bundle made after the event):
        // its paid events' registration forms are rebuilt, so they offer it.
        if (class_exists(\Iquesters\Commerce\Models\Product::class)) {
            $resync = function ($product) {
                \Iquesters\Event\Models\Event::query()
                    ->with('organisation')
                    ->where('organisation_id', $product->organisation_id)
                    ->where('is_paid', true)
                    ->where(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())->orWhere('ends_at', '>=', now()))
                    ->get()
                    ->each(fn ($event) => \Iquesters\Event\Support\EventForms::syncPaid($event));
            };
            \Iquesters\Commerce\Models\Product::saved($resync);
            \Iquesters\Commerce\Models\Product::deleted($resync);
            // A code for its tickets (free pass, money off): the form asks for one, or no more.
            \Iquesters\Commerce\Models\ProductDiscount::saved($resync);
            \Iquesters\Commerce\Models\ProductDiscount::deleted($resync);
            // A bundle's items are saved after the bundle (e.g. a ticket + a membership): rebuild then too.
            if (class_exists(\Iquesters\Commerce\Models\ProductBundleItem::class)) {
                $byItem = fn ($item) => ($bundle = \Iquesters\Commerce\Models\Product::query()->find($item->bundle_id)) ? $resync($bundle) : null;
                \Iquesters\Commerce\Models\ProductBundleItem::saved($byItem);
                \Iquesters\Commerce\Models\ProductBundleItem::deleted($byItem);
            }
        }
    }
}
