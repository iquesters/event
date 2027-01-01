<?php

/*
|--------------------------------------------------------------------------
| Event API v1  →  /api/event/v1/...
|--------------------------------------------------------------------------
| Loaded by foundation's ModuleApi (declared in composer.json extra.platform.api),
| which adds the /api/event/v1 prefix, the api middleware, the rate limit and the
| "api.event.v1." name prefix.
|
| The events anyone may find (Http\Controllers\Api\PublicEventApiController), for the
| website's list page (/explore/events) and the apps. No sign-in needed. From this
| website's own pages the person's session is read (ModuleApi adds Sanctum's stateful
| middleware): their members-only events, what they registered for. Apps send a Bearer token.
|
| My events (Http\Controllers\Api\MyRegistrationsApiController): the signed-in person's
| registrations, upcoming or past, and one with its pass. Sign-in needed.
|
| Registering from an app (Http\Controllers\Api\RegisterApiController): the event page's
| registration form (a form schema) filled in from their account, the total so far for a paid
| event, and registering (a paid one makes the order to pay). Sign-in needed.
|
| Feedback (Http\Controllers\Api\PublicFeedbackApiController): a form for anyone, saved page by
| page. No sign-in needed; the calls for a response need its token.
|
| Venue and seating: public/events/{uid}/seats is the seat map; me/events/{uid}/seats/hold
| keeps chosen seats for a few minutes; the register and quote calls take seats: [keys].
*/

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Http\Controllers\Api\MyRegistrationsApiController;
use Iquesters\Event\Http\Controllers\Api\MyScheduleApiController;
use Iquesters\Event\Http\Controllers\Api\PublicEventApiController;
use Iquesters\Event\Http\Controllers\Api\PublicFeedbackApiController;
use Iquesters\Event\Http\Controllers\Api\MyRegistrationActionsApiController;
use Iquesters\Event\Http\Controllers\Api\RegisterApiController;
use Iquesters\Foundation\Support\Uid;

Route::prefix('public')->name('public.')
    ->middleware('throttle:event-public')
    ->group(function () {
        Route::get('events', [PublicEventApiController::class, 'index'])->name('events.index');
        Route::get('events/facets', [PublicEventApiController::class, 'facets'])->name('events.facets');
        Route::get('events/{uid}', [PublicEventApiController::class, 'show'])->where('uid', Uid::PATTERN)->name('events.show');
        // Venue and seating: the seat map (signed in, the viewer's own seats and holds are marked).
        Route::get('events/{uid}/seats', [PublicEventApiController::class, 'seats'])->where('uid', Uid::PATTERN)->name('events.seats');
    });
// Events booked on another website: our website tells us someone opened the page (all its visitors come from one address).
Route::post('public/events/{uid}/booking-views', [PublicEventApiController::class, 'bookingView'])->where('uid', Uid::PATTERN)->middleware('throttle:event-booking-views')->name('public.events.booking-views');

// Feedback for anyone who scans the code: a whole hall may come from one address, so its limits are settings of their own.
Route::prefix('public/feedback')->name('public.feedback.')->controller(PublicFeedbackApiController::class)->where(['uid' => Uid::PATTERN, 'question' => '[0-9]+'])->group(function () {
    Route::post('{uid}/responses', 'start')->middleware('throttle:event-feedback-starts')->name('start');
    Route::middleware('throttle:event-feedback-steps')->group(function () {
        Route::get('{uid}', 'show')->name('show');
        Route::get('responses/{uid}', 'resume')->name('resume');
        Route::patch('responses/{uid}', 'details')->name('details');
        Route::put('responses/{uid}/answers/{question}', 'answer')->name('answer');
        Route::post('responses/{uid}/submit', 'submit')->name('submit');
    });
});

Route::middleware('auth:sanctum')->prefix('me')->name('me.')->group(function () {
    Route::get('registrations', [MyRegistrationsApiController::class, 'index'])->name('registrations.index');
    Route::get('registrations/{uid}', [MyRegistrationsApiController::class, 'show'])->where('uid', Uid::PATTERN)->name('registrations.show');

    Route::get('events/{uid}/registration', [RegisterApiController::class, 'form'])->where('uid', Uid::PATTERN)->name('events.registration');
    Route::post('events/{uid}/quote', [RegisterApiController::class, 'quote'])->where('uid', Uid::PATTERN)->middleware('throttle:60,1,event-quote')->name('events.quote');
    Route::post('events/{uid}/register', [RegisterApiController::class, 'register'])->where('uid', Uid::PATTERN)->middleware('throttle:10,1,event-register')->name('events.register');
    // Venue and seating: keep the chosen seats for a few minutes while the form is filled in.
    Route::post('events/{uid}/seats/hold', [RegisterApiController::class, 'holdSeats'])->where('uid', Uid::PATTERN)->middleware('throttle:60,1,event-seats')->name('events.seats.hold');

    // Schedule: reserve seats at a limited session, give them back; change the days they come.
    Route::controller(MyScheduleApiController::class)->where(['uid' => Uid::PATTERN, 'session' => Uid::PATTERN])->middleware('throttle:30,1,event-schedule')->group(function () {
        Route::post('events/{uid}/sessions/{session}/reserve', 'reserve')->name('events.sessions.reserve');
        Route::post('events/{uid}/sessions/{session}/cancel', 'cancel')->name('events.sessions.cancel');
        Route::put('events/{uid}/days', 'days')->name('events.days');
    });

    // The registrant's own actions (the event page's buttons): cancel, change who comes, correct details, feedback.
    Route::controller(MyRegistrationActionsApiController::class)->where(['uid' => Uid::PATTERN])->middleware('throttle:30,1,event-my-registration')->group(function () {
        Route::post('events/{uid}/cancel', 'cancel')->name('events.cancel');
        Route::get('events/{uid}/change', 'changeForm')->name('events.change.form');
        Route::post('events/{uid}/change', 'change')->name('events.change');
        Route::get('events/{uid}/details', 'detailsForm')->name('events.details.form');
        Route::put('events/{uid}/details', 'details')->name('events.details');
        Route::get('events/{uid}/feedback', 'feedbackForm')->name('events.feedback.form');
        Route::post('events/{uid}/feedback', 'sendFeedback')->name('events.feedback');
    });
});
