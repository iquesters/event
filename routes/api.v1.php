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
*/

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Http\Controllers\Api\MyRegistrationsApiController;
use Iquesters\Event\Http\Controllers\Api\PublicEventApiController;
use Iquesters\Event\Http\Controllers\Api\MyRegistrationActionsApiController;
use Iquesters\Event\Http\Controllers\Api\RegisterApiController;

Route::prefix('public')->name('public.')
    ->middleware('throttle:60,1')
    ->group(function () {
        Route::get('events', [PublicEventApiController::class, 'index'])->name('events.index');
        Route::get('events/facets', [PublicEventApiController::class, 'facets'])->name('events.facets');
        Route::get('events/{uid}', [PublicEventApiController::class, 'show'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('events.show');
    });

Route::middleware('auth:sanctum')->prefix('me')->name('me.')->group(function () {
    Route::get('registrations', [MyRegistrationsApiController::class, 'index'])->name('registrations.index');
    Route::get('registrations/{uid}', [MyRegistrationsApiController::class, 'show'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('registrations.show');

    Route::get('events/{uid}/registration', [RegisterApiController::class, 'form'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('events.registration');
    Route::post('events/{uid}/quote', [RegisterApiController::class, 'quote'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->middleware('throttle:60,1')->name('events.quote');
    Route::post('events/{uid}/register', [RegisterApiController::class, 'register'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->middleware('throttle:10,1')->name('events.register');

    // The registrant's own actions (the event page's buttons): cancel, change who comes, correct details, feedback.
    Route::controller(MyRegistrationActionsApiController::class)->where(['uid' => '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}'])->middleware('throttle:30,1')->group(function () {
        Route::post('events/{uid}/cancel', 'cancel')->name('events.cancel');
        Route::get('events/{uid}/change', 'changeForm')->name('events.change.form');
        Route::post('events/{uid}/change', 'change')->name('events.change');
        Route::get('events/{uid}/details', 'detailsForm')->name('events.details.form');
        Route::put('events/{uid}/details', 'details')->name('events.details');
        Route::get('events/{uid}/feedback', 'feedbackForm')->name('events.feedback.form');
        Route::post('events/{uid}/feedback', 'sendFeedback')->name('events.feedback');
    });
});
