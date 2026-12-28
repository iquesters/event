<?php

namespace Iquesters\Event;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Event\Console\ExpireBookings;
use Iquesters\Event\Console\TimesToUtc;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Reports\EventNumbers;
use Iquesters\Event\Reports\RegistrationsReport;
use Iquesters\Event\Support\AccountData;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMoneyHold;
use Iquesters\Event\Support\EventNotifications;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Deploying;
use Iquesters\Foundation\Support\MasterList;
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

        // How often one address may ask for the public events, and count page views of one event booked elsewhere: settings.
        $public = fn (Request $request) => Limit::perMinute((int) ConfProvider::from(Module::EVENT)->public_requests_per_minute)->by((string) $request->ip());
        RateLimiter::for('event-public', $public);
        RateLimiter::for('event-booking-views', fn (Request $request) => [
            $public($request),
            Limit::perHour((int) ConfProvider::from(Module::EVENT)->booking_views_per_hour)->by($request->ip().'|'.strtolower((string) $request->route('uid'))),
        ]);

        // A guest's relation: master data an admin edits (event:seed writes the first choices).
        MasterList::define(EventRegistration::RELATION_LIST, 'Relation', EventRegistration::RELATIONS);
        MasterList::define(EventRegistration::MEAL_LIST, 'Meal', EventRegistration::MEALS);

        // The forms of one event (registration, change, add attendee, days, feedback): built when opened.
        EventForms::registerLive();

        // Its actions in the activity log, with their words.
        EventActivity::register();

        // Deleting or merging accounts (foundation AccountLifecycle): paid upcoming registrations
        // wait, registrations kept as "Deleted user", or moved (both kept when in one event).
        AccountData::register();

        // A new version went live: the time to pay stood still meanwhile (foundation Deploying).
        Deploying::whenOver('event', fn (int $seconds) => EventRegistration::query()
            ->whereIn('status', [EventRegistration::STATUS_AWAITING_PAYMENT])
            ->where('pay_by', '>', Deploying::since())
            ->update(['pay_by' => DB::raw('DATE_ADD(pay_by, INTERVAL '.$seconds.' SECOND)')]));

        Deploying::whenOver('event seats', fn (int $seconds) => EventPlace::query()
            ->whereNull('registration_id')->where('held_until', '>', Deploying::since())
            ->update(['held_until' => DB::raw('DATE_ADD(held_until, INTERVAL '.$seconds.' SECOND)')]));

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
    }
}
