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
*/

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Http\Controllers\Api\MyRegistrationsApiController;
use Iquesters\Event\Http\Controllers\Api\PublicEventApiController;

Route::prefix('public')->name('public.')
    ->middleware('throttle:60,1')
    ->group(function () {
        Route::get('events', [PublicEventApiController::class, 'index'])->name('events.index');
        Route::get('events/{uid}', [PublicEventApiController::class, 'show'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('events.show');
    });

Route::middleware('auth:sanctum')->prefix('me')->name('me.')->group(function () {
    Route::get('registrations', [MyRegistrationsApiController::class, 'index'])->name('registrations.index');
    Route::get('registrations/{uid}', [MyRegistrationsApiController::class, 'show'])->where('uid', '[0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{26}')->name('registrations.show');
});
