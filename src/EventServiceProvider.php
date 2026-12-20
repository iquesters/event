<?php

namespace Iquesters\Event;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event as Events;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Commerce\Models\Product;
use Iquesters\Commerce\Models\ProductBundleItem;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Event\Console\ExpireBookings;
use Iquesters\Event\Console\TimesToUtc;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Reports\EventNumbers;
use Iquesters\Event\Reports\RegistrationsReport;
use Iquesters\Event\Support\AccountData;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMoneyHold;
use Iquesters\Event\Support\EventNotifications;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Organisation\Support\PublicPage;
use Iquesters\Payment\Contracts\MoneyHold;
use Iquesters\Payment\Support\OrderChangeLinks;

class EventServiceProvider extends BaseServiceProvider
{
    // Routes, views, migrations, the seeder command and the conf are
    // auto-detected by BaseServiceProvider.

    public function register(): void
    {
        parent::register();

        // Its numbers on the module's dashboard, and its reports (drawn by iquesters/report, if installed).
        $this->app->tag([EventNumbers::class], DashboardNumbers::TAG);
        $this->app->tag([RegistrationsReport::class], Report::TAG);
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        Uid::acceptLegacyFor('Iquesters\\Event\\Http\\Controllers', '2026_12_09_000002_event_uids_to_uuid7');

        // Deleting or merging accounts (foundation AccountLifecycle): paid upcoming registrations
        // wait, registrations kept as "Deleted user", or moved (both kept when in one event).
        AccountData::register();

        // Once after updating: older events' times (typed in local time) to UTC. Every minute:
        // bookings not paid in time (the time to book, setting booking_minutes) are cancelled.
        if ($this->app->runningInConsole()) {
            $this->commands([TimesToUtc::class, ExpireBookings::class]);
        }
        $this->callAfterResolving(Schedule::class, function ($schedule) {
            $schedule->command('event:expire-bookings')->everyMinute()->withoutOverlapping();
        });

        // Its messages (registration received / confirmed), when notifications is installed.
        EventNotifications::register();

        // The Attendees list's rows (resources/views/records/attendee/summary): only with
        // iquesters/user-interface, which renders them.
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $this->app->make($registry)->register(EventTables::ATTENDEE_ROW, 'event::records.attendee.summary', 'summary', 'Attendee (name, status badge, order, people)');
        }

        // The pay page's "Change registration" (before going on to pay): back to the event page, the change form open.
        if (class_exists(OrderChangeLinks::class)) {
            OrderChangeLinks::register(EventRegistration::ORDER_REF, function ($order) {
                $registration = EventRegistration::query()->with('event:id,uid')->find($order->ref_id);

                return $registration?->event ? PublicSite::route('events.show', ['uid' => $registration->event->uid, 'change' => 1]).'#change-registration' : null;
            }, 'Change registration');
        }

        // A paid registration follows its order: under review, confirmed (paid), back to awaiting payment (rejected), cancelled.
        if (class_exists(OrderStatusChanged::class)) {
            Events::listen(OrderStatusChanged::class, fn (OrderStatusChanged $e) => EventPaidRegistrar::syncFromOrder($e->order));
        }

        // Its orders' online money is held until the event is over (payment module, if installed).
        // Looked for here: without that module the class itself can't be loaded.
        if (interface_exists(MoneyHold::class)) {
            EventMoneyHold::register($this->app);
        }

        // The organisation's public page (/o/{uid}): its public events: Upcoming and Past tabs (up to 6 each).
        if (class_exists(PublicPage::class)) {
            app(PublicPage::class)->section('events', function ($organisation) {
                $public = fn () => Event::query()
                    ->with('organisation')
                    ->where('organisation_id', $organisation->id)
                    ->where('visibility', Event::VISIBILITY_PUBLIC)
                    ->whereNotIn('status', [Event::STATUS_DRAFT, Event::STATUS_CANCELLED]);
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
        if (class_exists(Product::class)) {
            $resync = function ($product) {
                Event::query()
                    ->with('organisation')
                    ->where('organisation_id', $product->organisation_id)
                    ->where('is_paid', true)
                    ->where(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', now()->startOfDay())->orWhere('ends_at', '>=', now()))
                    ->get()
                    ->each(fn ($event) => EventForms::syncPaid($event));
            };
            Product::saved($resync);
            Product::deleted($resync);
            // A code for its tickets (free pass, money off): the form asks for one, or no more.
            ProductDiscount::saved($resync);
            ProductDiscount::deleted($resync);
            // A bundle's items are saved after the bundle (e.g. a ticket + a membership): rebuild then too.
            if (class_exists(ProductBundleItem::class)) {
                $byItem = fn ($item) => ($bundle = Product::query()->find($item->bundle_id)) ? $resync($bundle) : null;
                ProductBundleItem::saved($byItem);
                ProductBundleItem::deleted($byItem);
            }
        }
    }
}
