<?php

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Http\Controllers\AgendaScreenController;
use Iquesters\Event\Http\Controllers\BookingLinkController;
use Iquesters\Event\Http\Controllers\CrewPageController;
use Iquesters\Event\Http\Controllers\EventAgendaController;
use Iquesters\Event\Http\Controllers\EventAgendaSessionController;
use Iquesters\Event\Http\Controllers\EventController;
use Iquesters\Event\Http\Controllers\EventFeedbackController;
use Iquesters\Event\Http\Controllers\EventFeedbackManageController;
use Iquesters\Event\Http\Controllers\EventManageController;
use Iquesters\Event\Http\Controllers\EventMessageController;
use Iquesters\Event\Http\Controllers\EventCheckInController;
use Iquesters\Event\Http\Controllers\EventCodeController;
use Iquesters\Event\Http\Controllers\EventCrewController;
use Iquesters\Event\Http\Controllers\EventFoodController;
use Iquesters\Event\Http\Controllers\EventScheduleController;
use Iquesters\Event\Http\Controllers\EventScreenController;
use Iquesters\Event\Http\Controllers\EventVenueController;
use Iquesters\Event\Http\Controllers\ExploreEventController;
use Iquesters\Event\Http\Controllers\PublicEventController;
use Iquesters\Foundation\Http\Middleware\EnsureHostAccess;
use Iquesters\Foundation\Support\Uid;

$ulid = Uid::PATTERN;

Route::middleware('web')->group(function () use ($ulid) {
    // A public event's page (no sign-in): /e/{uid}. An old address by name (/e/{slug}) redirects to it.
    // Attendee pages: off with the event setting public_pages (then they go to the public site).
    Route::get('e/{key}', [PublicEventController::class, 'show'])->where('key', '[A-Za-z0-9-]+')->middleware('public.pages:event')->name('events.public');
    // Booked on another website: counts the click and opens the link saved on the event (also when the event pages are on another site).
    Route::get('e/{uid}/book', [BookingLinkController::class, 'open'])->where('uid', $ulid)->middleware('throttle:60,1,event-book')->name('events.book');
    // The events anyone may find (public ones; signed in, also their organisations' members-only ones).
    Route::get('explore/events', [ExploreEventController::class, 'index'])->middleware('public.pages:event')->name('events.explore');
    // An event's screen for the hall (Screens): no sign-in, its address is its key.
    Route::get('screen/{key}', [EventScreenController::class, 'show'])->where('key', '[A-Za-z0-9]{32}')->name('events.screen');
    Route::get('screen/{key}/data', [EventScreenController::class, 'data'])->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:30,1,event-screen')->name('events.screen.data');
    // A feedback form (the QR poster links here): its pages are on the public site; without one, the event's form on one page.
    Route::get('feedback/{uid}', [EventFeedbackController::class, 'open'])->where('uid', $ulid)->middleware('public.pages:event')->name('events.feedback.form');
    // The agenda screen for the hall (Agenda): likewise. Every screen of a hall asks from the same internet address.
    Route::get('agenda/{key}', [AgendaScreenController::class, 'show'])->where('key', '[A-Za-z0-9]{32}')->name('events.agenda.screen');
    Route::get('agenda/{key}/data', [AgendaScreenController::class, 'data'])->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:120,1,event-agenda-screen')->name('events.agenda.screen.data');

    Route::middleware('auth')->group(function () use ($ulid) {
        // An event's admins and its crew with that duty (EventAccess::may(), in the controllers). Crew administer
        // no organisation, so these are open to them also when this site is for hosts only.
        Route::withoutMiddleware(EnsureHostAccess::class)->prefix('events/manage')->name('events.manage.')->group(function () use ($ulid) {
            // Check-in at the entrance: the scanner page (phone camera, or the code typed in), check in, undo.
            Route::get('/{uid}/check-in', [EventCheckInController::class, 'show'])->where('uid', $ulid)->name('check-in');
            // Who is on a pass (the code isn't put in an address); each person is checked in through foundation's API.
            Route::post('/{uid}/check-in', [EventCheckInController::class, 'pass'])->where('uid', $ulid)->middleware('throttle:120,1,event-check-in')->name('check-in.pass');

            // Run the agenda, on the day: the page and its data. Each press is saved through foundation's business entity API (event-agenda).
            Route::get('/{uid}/agenda', [EventAgendaController::class, 'show'])->where('uid', $ulid)->name('agenda');
            Route::get('/{uid}/agenda/data', [EventAgendaController::class, 'data'])->where('uid', $ulid)->middleware('throttle:120,1,event-agenda-data')->name('agenda.data');

            // The rooms to choose from, in the session form and in Reschedule ({uid}: the event, or the session).
            Route::get('/schedule/rooms/{uid}', [EventScheduleController::class, 'roomOptions'])->where('uid', $ulid)->name('schedule.room-options');

            // Screens: the screen's settings, the feedback wall (generic table event-wall; form event-wall-post).
            Route::get('/{uid}/screen', [EventScreenController::class, 'manage'])->where('uid', $ulid)->name('screen');
            Route::put('/{uid}/screen', [EventScreenController::class, 'save'])->where('uid', $ulid)->name('screen.save');
            Route::get('/{uid}/screen/wall', [EventScreenController::class, 'wall'])->where('uid', $ulid)->name('screen.wall');
            Route::get('/{uid}/screen/wall/{post}', [EventScreenController::class, 'wallRecord'])->where(['uid' => $ulid, 'post' => $ulid])->name('screen.wall.record');
            Route::put('/screen/posts/{uid}', [EventScreenController::class, 'savePost'])->where('uid', $ulid)->name('screen.post');
        });
        // The crew: their dashboard (the invitation's link), the small attendee list, the food counter. Scans and food are saved through foundation's API.
        Route::withoutMiddleware(EnsureHostAccess::class)->prefix('events/crew')->name('events.crew.')->group(function () use ($ulid) {
            Route::get('/{uid}', [CrewPageController::class, 'show'])->where('uid', $ulid)->name('show');
            Route::get('/{uid}/attendees', [CrewPageController::class, 'attendees'])->where('uid', $ulid)->name('attendees');
            Route::get('/{uid}/attendees/data', [CrewPageController::class, 'attendeesData'])->where('uid', $ulid)->name('attendees.data');
            Route::get('/{uid}/food', [EventFoodController::class, 'show'])->where('uid', $ulid)->name('food');
            Route::get('/{uid}/food/data', [EventFoodController::class, 'data'])->where('uid', $ulid)->middleware('throttle:120,1,event-crew-food')->name('food.data');
        });

        // Super-admins and organisation admins; the controller limits them to their organisations.
        Route::middleware('ensure.event.manager')->prefix('events/manage')->name('events.manage.')->group(function () use ($ulid) {
            Route::get('/', [EventManageController::class, 'index'])->name('index');
            // The generic table's rows (data_url) and records; the record's links section.
            Route::get('/data', [EventManageController::class, 'data'])->name('data');
            Route::get('/data/{uid}', [EventManageController::class, 'record'])->where('uid', $ulid)->name('record');
            Route::get('/{uid}/links', [EventManageController::class, 'links'])->where('uid', $ulid)->name('links');
            // Options of the event form's selects.
            Route::get('/options/organisations', [EventManageController::class, 'organisationOptions'])->name('options.organisations');
            Route::get('/options/types', [EventManageController::class, 'typeOptions'])->name('options.types');
            Route::get('/options/booking', [BookingLinkController::class, 'options'])->name('options.booking');
            Route::post('/booking/preview', [BookingLinkController::class, 'preview'])->middleware('throttle:120,1,event-booking-preview')->name('booking.preview');
            // The event-details form posts here.
            Route::post('/', [EventManageController::class, 'store'])->name('store');
            Route::get('/{uid}/edit', [EventManageController::class, 'edit'])->where('uid', $ulid)->name('edit');
            Route::put('/{uid}', [EventManageController::class, 'update'])->where('uid', $ulid)->name('update');
            Route::get('/{uid}/attendees', [EventManageController::class, 'attendees'])->where('uid', $ulid)->name('attendees');
            // The Attendees list (generic table): its rows and one record; the registration panel.
            Route::get('/{uid}/attendees/data', [EventManageController::class, 'attendeesData'])->where('uid', $ulid)->name('attendees.data');
            Route::get('/{uid}/attendees/data/{registration}', [EventManageController::class, 'attendeeRecord'])->where(['uid' => $ulid, 'registration' => $ulid])->name('attendees.record');
            Route::get('/registrations/{uid}/summary', [EventManageController::class, 'registrationSummary'])->where('uid', $ulid)->name('registrations.summary');
            // The reminder to everyone registered, with a button.
            Route::post('/{uid}/reminder', [EventManageController::class, 'sendReminder'])->where('uid', $ulid)->middleware('throttle:10,1,event-reminder')->name('reminder');
            // A message an organiser writes, to everyone registered or to some of them (form event-message).
            Route::get('/{uid}/message/channels', [EventMessageController::class, 'channels'])->where('uid', $ulid)->name('message.channels');
            Route::get('/{uid}/message/people', [EventMessageController::class, 'people'])->where('uid', $ulid)->name('message.people');
            Route::post('/{uid}/message/preview', [EventMessageController::class, 'preview'])->where('uid', $ulid)->middleware('throttle:120,1,event-message-preview')->name('message.preview');
            Route::post('/{uid}/message', [EventMessageController::class, 'store'])->where('uid', $ulid)->middleware('throttle:10,1,event-message')->name('message');
            Route::get('/{uid}/attendees.csv', [EventManageController::class, 'export'])->where('uid', $ulid)->name('export');
            // Crew: who helps at the event (/list/{table event-crew}?event={uid}; forms event-crew-add, event-crew-edit).
            Route::get('/crew/data', [EventCrewController::class, 'data'])->name('crew.data');
            Route::get('/crew/data/{crew}', [EventCrewController::class, 'record'])->where('crew', $ulid)->name('crew.record');
            Route::get('/crew/duties/{uid}', [EventCrewController::class, 'duties'])->where('uid', $ulid)->name('crew.duties');
            // Paid events: admins add attendees (crew, invited guests, desk payments) and cancel unpaid ones.
            Route::post('/{uid}/attendees', [EventManageController::class, 'addAttendee'])->where('uid', $ulid)->name('attendees.add');
            Route::get('/registrations/{uid}', [EventManageController::class, 'registration'])->where('uid', $ulid)->name('registrations.show');
            Route::post('/registrations/{uid}/cancel', [EventManageController::class, 'cancelRegistration'])->where('uid', $ulid)->name('registrations.cancel');
            // Gone on to pay but not paid: let the registrant change who comes again (no payment details sent).
            Route::post('/registrations/{uid}/unlock', [EventManageController::class, 'unlockRegistration'])->where('uid', $ulid)->name('registrations.unlock');
            // Correct a registration's details (names, mobiles, meals, a member's details): any time.
            Route::put('/registrations/{uid}', [EventManageController::class, 'updateRegistration'])->where('uid', $ulid)->name('registrations.update');

            // Paid events: free passes and discount codes (generic table event-codes; forms event-code-add, event-code).
            Route::get('/{uid}/codes', [EventCodeController::class, 'index'])->where('uid', $ulid)->name('codes');
            Route::get('/{uid}/codes/tickets', [EventCodeController::class, 'tickets'])->where('uid', $ulid)->name('codes.tickets');
            Route::get('/{uid}/codes/data', [EventCodeController::class, 'data'])->where('uid', $ulid)->name('codes.data');
            Route::get('/{uid}/codes/data/{code}', [EventCodeController::class, 'record'])->where(['uid' => $ulid, 'code' => $ulid])->name('codes.record');
            Route::post('/{uid}/codes', [EventCodeController::class, 'store'])->where('uid', $ulid)->name('codes.store');
            Route::put('/codes/{uid}', [EventCodeController::class, 'update'])->where('uid', $ulid)->name('codes.update');

            // Venue and seating: saved venues (generic table event-venues; form event-venue), the event form's options, an event's seats.
            Route::get('/venues', [EventVenueController::class, 'index'])->name('venues');
            Route::get('/venues/data', [EventVenueController::class, 'data'])->name('venues.data');
            Route::get('/venues/data/{uid}', [EventVenueController::class, 'record'])->where('uid', $ulid)->name('venues.record');
            // Add and edit a venue: pages of their own (their address), the zones beside the live plan.
            Route::get('/venues/create', [EventVenueController::class, 'create'])->name('venues.create');
            Route::get('/venues/{uid}/edit', [EventVenueController::class, 'edit'])->where('uid', $ulid)->name('venues.edit');
            Route::post('/venues/blocked', [EventVenueController::class, 'blockedText'])->middleware('throttle:120,1,event-venue-blocked')->name('venues.blocked');
            Route::post('/venues', [EventVenueController::class, 'store'])->name('venues.store');
            Route::put('/venues/{uid}', [EventVenueController::class, 'update'])->where('uid', $ulid)->name('venues.update');
            // The venue form's live seat plan while typing (nothing saved).
            Route::post('/venues/preview', [EventVenueController::class, 'preview'])->middleware('throttle:120,1,event-venue-preview')->name('venues.preview');
            // A venue's seat plan: a section of its record.
            Route::get('/venues/{uid}/plan', [EventVenueController::class, 'plan'])->where('uid', $ulid)->name('venues.plan');
            // A click on a seat of the plan: block it, or free it again.
            Route::post('/venues/{uid}/seats', [EventVenueController::class, 'toggleSeat'])->where('uid', $ulid)->name('venues.seats');
            // The layout editor: where each block and the stage are on the plan (drag, turn, save).
            Route::get('/venues/{uid}/layout/data', [EventVenueController::class, 'layoutData'])->where('uid', $ulid)->name('venues.layout.data');
            Route::put('/venues/{uid}/layout', [EventVenueController::class, 'saveLayout'])->where('uid', $ulid)->name('venues.layout.save');
            Route::get('/options/venues', [EventVenueController::class, 'venueOptions'])->name('options.venues');
            Route::get('/options/zones', [EventVenueController::class, 'zoneOptions'])->name('options.zones');
            Route::get('/options/arrangements', [EventVenueController::class, 'arrangementOptions'])->name('options.arrangements');
            Route::get('/{uid}/seats', [EventVenueController::class, 'seats'])->where('uid', $ulid)->name('seats');

            // Agenda: days, rooms and sessions (generic tables event-days, event-rooms, event-agenda-sessions; forms ScheduleForms).
            Route::controller(EventScheduleController::class)->group(function () use ($ulid) {
                Route::get('/{uid}/schedule', 'index')->where('uid', $ulid)->name('schedule');
                Route::get('/{uid}/schedule/days', 'days')->where('uid', $ulid)->name('schedule.days');
                Route::get('/{uid}/schedule/days/{day}', 'day')->where(['uid' => $ulid, 'day' => $ulid])->name('schedule.day');
                Route::get('/{uid}/schedule/rooms', 'rooms')->where('uid', $ulid)->name('schedule.rooms');
                Route::get('/{uid}/schedule/rooms/{room}', 'room')->where(['uid' => $ulid, 'room' => $ulid])->name('schedule.room');
                Route::get('/{uid}/schedule/sessions', 'sessions')->where('uid', $ulid)->name('schedule.sessions');
                Route::get('/{uid}/schedule/sessions/{session}', 'session')->where(['uid' => $ulid, 'session' => $ulid])->name('schedule.session');
                Route::get('/sessions/{uid}', 'showSession')->where('uid', $ulid)->name('sessions.show');
            });

            // Feedback: an event's forms and the feedback given on one are lists (/list/{table event-feedback-forms}?event={uid},
            // /list/{table event-feedback-responses}?form={uid}); for one form ({uid}) its questions, results, CSV and QR poster.
            Route::controller(EventFeedbackManageController::class)->name('feedback.')->where(['uid' => $ulid])->group(function () {
                Route::get('/feedback/forms/data', 'forms')->name('forms');
                Route::get('/feedback/forms/data/{uid}', 'form')->name('form');
                Route::get('/feedback/responses/data', 'responses')->name('responses');
                Route::get('/feedback/responses/data/{uid}', 'response')->name('response');
                Route::get('/feedback/{uid}/questions', 'questions')->name('questions');
                Route::put('/feedback/{uid}/questions', 'saveQuestions')->name('questions.save');
                Route::put('/feedback/{uid}/preset', 'preset')->name('preset');
                Route::get('/feedback/{uid}/results', 'results')->name('results');
                Route::get('/feedback/{uid}/results.csv', 'export')->name('export');
                Route::get('/feedback/{uid}/poster', 'poster')->name('poster');
                // {uid} = the event: its forms. Its questions, results and poster had these addresses while it had one form.
                Route::get('/{uid}/feedback', 'index')->name('index');
                Route::get('/{uid}/feedback/{page}', 'index')->whereIn('page', ['questions', 'poster'])->name('index.old');
            });
        });

        // Members: their organisations' events. The list checks the public_pages setting itself:
        // off, an organiser goes to their events here (Manage events), anyone else to the public site.
        Route::get('events', [EventController::class, 'index'])->name('events.index');
        Route::prefix('events')->name('events.')->middleware('public.pages:event')->group(function () use ($ulid) {
            Route::get('/{uid}', [EventController::class, 'show'])->where('uid', $ulid)->name('show');
            Route::post('/{uid}/register', [EventController::class, 'register'])->where('uid', $ulid)->name('register');
            // Paid events: the registration with guests and meals; then the pay page.
            Route::post('/{uid}/pay-register', [EventController::class, 'payRegister'])->where('uid', $ulid)->middleware('throttle:10,1,event-register')->name('pay-register');
            Route::post('/{uid}/pay-quote', [EventController::class, 'payQuote'])->where('uid', $ulid)->middleware('throttle:60,1,event-quote')->name('pay-quote');
            // Before going on to pay: change who comes (the same order, at today's prices).
            Route::post('/{uid}/pay-register/change', [EventController::class, 'changeRegistration'])->where('uid', $ulid)->middleware('throttle:10,1,event-change')->name('pay-register.change');
            // The registrant corrects their registration's details until registration closes.
            Route::put('/{uid}/registration', [EventController::class, 'updateRegistration'])->where('uid', $ulid)->name('registration.update');
            Route::delete('/{uid}/register', [EventController::class, 'cancel'])->where('uid', $ulid)->name('cancel');
            // Agenda: reserve seats at a limited session ({uid} = the session), give them back; change the days they come.
            Route::post('/sessions/{uid}/reserve', [EventAgendaSessionController::class, 'reserve'])->where('uid', $ulid)->middleware('throttle:30,1,event-agenda-session')->name('sessions.reserve');
            Route::delete('/sessions/{uid}/reserve', [EventAgendaSessionController::class, 'unreserve'])->where('uid', $ulid)->name('sessions.unreserve');
            Route::put('/{uid}/days', [EventAgendaSessionController::class, 'days'])->where('uid', $ulid)->name('days');
            // Feedback on one page: the event's first open form (older QR posters link here).
            Route::get('/{uid}/feedback', [EventFeedbackController::class, 'show'])->where('uid', $ulid)->name('feedback.show');
            Route::post('/{uid}/feedback', [EventFeedbackController::class, 'store'])->where('uid', $ulid)->middleware('throttle:event-feedback-starts')->name('feedback.store');
        });
    });
});
