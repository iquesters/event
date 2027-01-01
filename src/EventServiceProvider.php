<?php

namespace Iquesters\Event;

use Diglactic\Breadcrumbs\Breadcrumbs;
use Diglactic\Breadcrumbs\Generator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Event\Console\ExpireBookings;
use Iquesters\Event\Console\PruneFeedbackVisitors;
use Iquesters\Event\Console\SendReminders;
use Iquesters\Event\Console\TimesToUtc;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaChange;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Reports\EventNumbers;
use Iquesters\Event\Reports\RegistrationsReport;
use Iquesters\Event\Services\AgendaRun;
use Iquesters\Event\Support\AccountData;
use Iquesters\Event\Support\OrganisationInUse;
use Iquesters\Event\Support\AgendaDayRules;
use Iquesters\Event\Support\AgendaLinkRules;
use Iquesters\Event\Support\AgendaRoomRules;
use Iquesters\Event\Support\AgendaSessionAddRules;
use Iquesters\Event\Support\AgendaSessionRules;
use Iquesters\Event\Support\CheckInRules;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMoneyHold;
use Iquesters\Event\Support\EventNotifications;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\FeedbackFormRules;
use Iquesters\Event\Support\FeedbackResponseRules;
use Iquesters\Event\Support\MealScanRules;
use Iquesters\Event\Support\MealServingRules;
use Iquesters\Foundation\Reporting\DashboardNumbers;
use Iquesters\Foundation\Reporting\Report;
use Iquesters\Foundation\Security\HostAccess;
use Iquesters\Foundation\Services\Records\RecordRulesRegistry;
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

        // How often one address may ask for the public events, and count page views of those booked elsewhere: a setting.
        foreach (['event-feedback-starts' => 'feedback_starts_per_minute', 'event-feedback-steps' => 'feedback_steps_per_minute'] as $limit => $setting) {
            RateLimiter::for($limit, fn (Request $request) => Limit::perMinute((int) ConfProvider::from(Module::EVENT)->{$setting})->by($limit.'|'.$request->ip()));
        }
        foreach (['event-public', 'event-booking-views'] as $limit) {
            RateLimiter::for($limit, fn (Request $request) => Limit::perMinute((int) ConfProvider::from(Module::EVENT)->public_requests_per_minute)->by((string) $request->ip()));
        }

        // A guest's relation: master data an admin edits (event:seed writes the first choices).
        MasterList::define(EventRegistration::RELATION_LIST, 'Relation', EventRegistration::RELATIONS);
        MasterList::define(EventRegistration::MEAL_LIST, 'Meal', EventRegistration::MEALS);

        // The agenda's statuses: an admin may change their names, not their keys.
        MasterList::define(EventAgendaSession::STATUS_LIST, 'Agenda session status', EventAgendaSession::STATUSES, locked: true);
        MasterList::define(EventAgendaChange::ACTION_LIST, 'Agenda action', EventAgendaChange::ACTIONS, locked: true);
        MasterList::define(EventAgendaChange::STATUS_LIST, 'Agenda change status', EventAgendaChange::STATUSES, locked: true);

        // The crew's duties, and the statuses of check-ins and of the food counter: likewise.
        MasterList::define(EventCrew::DUTY_LIST, 'Event crew duty', EventCrew::DUTIES, locked: true);
        MasterList::define(EventCrewMember::STATUS_LIST, 'Event crew status', EventCrewMember::STATUSES, locked: true);
        MasterList::define(EventPersonCheckIn::STATUS_LIST, 'Event check-in status', EventPersonCheckIn::STATUSES, locked: true);
        MasterList::define(EventMealServing::STATUS_LIST, 'Event meal serving status', EventMealServing::STATUSES, locked: true);

        // Is a feedback form open?
        MasterList::define(EventFeedbackForm::STATUS_LIST, 'Event feedback form status', EventFeedbackForm::STATUSES, locked: true);

        // Who may run an agenda, make a new screen link or change days, rooms and sessions, and what is saved then.
        $rules = $this->app->make(RecordRulesRegistry::class);
        $rules->forBusinessEntity(AgendaRun::AGENDA, AgendaRun::class);
        $rules->forTable('events', AgendaLinkRules::class);
        $rules->forTable('event_days', AgendaDayRules::class);
        $rules->forTable('event_rooms', AgendaRoomRules::class);
        $rules->forTable('event_agenda_sessions', AgendaSessionAddRules::class);
        $rules->forBusinessEntity(AgendaSessionRules::SESSION, AgendaSessionRules::class);
        // The crew, and the food they hand out: a scan and Undo, then what was given.
        $rules->forBusinessEntity(EventCrewRules::CREW, EventCrewRules::class);
        $rules->forTable('event_meal_servings', MealScanRules::class);
        $rules->forTable('event_meal_serving_items', MealServingRules::class);
        $rules->forBusinessEntity(CheckInRules::CHECK_IN, CheckInRules::class);
        // Feedback forms; and the feedback given, which an organiser may only remove.
        $rules->forBusinessEntity(FeedbackFormRules::FORM, FeedbackFormRules::class);
        $rules->forTable('event_feedback_responses', FeedbackResponseRules::class);

        // Check-in and food: "Crew / Food", the way back for someone who came from there.
        Breadcrumbs::for('events.crew.food', fn (Generator $trail, string $uid) => $trail->push('Crew', route('events.crew.show', $uid))->push('Food'));
        Breadcrumbs::for('events.manage.check-in', function (Generator $trail, string $uid) {
            $event = Event::query()->where('uid', $uid)->first();
            $event && EventAccess::canManageEvent(auth()->user(), $event)
                ? $trail->push('Attendees', route('events.manage.attendees', $uid))
                : $trail->push('Crew', route('events.crew.show', $uid));
            $trail->push('Check-in');
        });

        // Crew land on their crew dashboard, and get in where the site is for hosts only.
        HostAccess::resolveWorkPageUsing(EventCrew::workPage(...));

        // The forms of one event (registration, change, add attendee, days, feedback): built when opened.
        EventForms::registerLive();

        // Its actions in the activity log, with their words.
        EventActivity::register();

        // Deleting or merging accounts (foundation AccountLifecycle): paid upcoming registrations
        // wait, registrations kept as "Deleted user", or moved (both kept when in one event).
        AccountData::register();

        // An organisation with an event that is not over yet can't be made inactive.
        OrganisationInUse::register();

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
        // Every five minutes: the reminder of events that start soon (setting reminder_hours).
        if ($this->app->runningInConsole()) {
            $this->commands([TimesToUtc::class, ExpireBookings::class, SendReminders::class, PruneFeedbackVisitors::class]);
        }
        $this->callAfterResolving(Schedule::class, function ($schedule) {
            $schedule->command('event:expire-bookings')->everyMinute()->withoutOverlapping();
            $schedule->command('event:send-reminders')->everyFiveMinutes()->withoutOverlapping();
            $schedule->command('event:prune-feedback-visitors')->daily()->withoutOverlapping();
        });

        // Its messages (registration received, confirmed, cancelled …): sent by notifications, when installed.
        EventNotifications::register();

        // The Attendees list's rows (resources/views/records/attendee/summary): only with
        // iquesters/user-interface, which renders them.
        $registry = 'Iquesters\UserInterface\Support\RecordComponents';
        if (class_exists($registry)) {
            $components = $this->app->make($registry);
            $components->register(EventTables::EVENT_ROW, 'event::records.event.summary', 'summary', 'Event (cover, status badge, when, where, registered)');
            $components->register(EventTables::EVENT_DETAILS, 'event::records.event.details', 'details', 'Event with its menus, numbers, tickets and agenda');
            $components->register(EventTables::VENUE_ROW, 'event::records.venue.summary', 'summary', 'Venue (status badge, address, how many it holds, zones)');
            $components->register(EventTables::VENUE_DETAILS, 'event::records.venue.details', 'details', 'Venue with its zones and seat plan');
            $components->register(EventTables::FEEDBACK_FORM_ROW, 'event::records.feedback_form.summary', 'summary', 'Feedback form (status badge, how many answered)');
            $components->register(EventTables::FEEDBACK_FORM_DETAILS, 'event::records.feedback_form.details', 'details', 'Feedback form with its numbers and links');
            $components->register(EventTables::FEEDBACK_RESPONSE_ROW, 'event::records.feedback_response.summary', 'summary', 'Feedback given (who, when, finished or not)');
            $components->register(EventTables::FEEDBACK_RESPONSE_DETAILS, 'event::records.feedback_response.details', 'details', 'Feedback given, with its answers');
            $components->register(EventTables::ATTENDEE_ROW, 'event::records.attendee.summary', 'summary', 'Attendee (name, status badge, order, people)');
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
