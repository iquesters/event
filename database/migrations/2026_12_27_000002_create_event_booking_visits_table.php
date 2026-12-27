<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Events booked on another website: one row each time someone opens the event's page
 * (view) or is sent on to the booking site (forward). Who it was is kept for a forward only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_booking_visits')) {
            return;
        }
        Schema::create('event_booking_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            // The event's organisation then.
            $table->unsignedBigInteger('organisation_id')->index();
            // view | forward
            $table->string('kind', 10);
            // Where they were: page | card | organisation | app
            $table->string('place', 20);
            // phone | computer
            $table->string('device', 10);
            // The booking site's name then: "example.com".
            $table->string('booking_host');
            // The same person's visits to this event that day: a code nobody can turn back into a person.
            $table->string('visitor', 32);
            // Who pressed the button: their account when signed in, else the address and browser.
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 1000)->nullable();
            // UTC.
            $table->dateTime('visited_at');
            $table->index(['event_id', 'kind', 'visited_at']);
            $table->index(['event_id', 'visitor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_booking_visits');
    }
};
