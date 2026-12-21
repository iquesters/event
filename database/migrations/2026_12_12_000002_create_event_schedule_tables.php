<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Schedule (feature pack): an event's days, its rooms and its sessions; seats
     * reserved at a limited session; check-in per day. One ticket covers every day
     * and session; a session with a seat limit is reserved for free.
     */
    public function up(): void
    {
        Schema::create('event_days', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            // The calendar date as the organiser saw it when the day was made (matches days to the event's dates).
            $table->date('date');
            $table->string('label', 80);
            // When it opens and closes (UTC); null: as the event.
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            // People that day (null: the event's own limit only).
            $table->unsignedInteger('capacity')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'date']);
        });

        Schema::create('event_rooms', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->string('name', 80);
            $table->unsignedInteger('capacity')->nullable();
            // Where it is: "First floor, left of the stage".
            $table->string('note')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('event_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            // Worked out from its start (the day of that date).
            $table->foreignId('day_id')->nullable()->constrained('event_days')->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('event_rooms')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            // Names, one per line.
            $table->text('speakers')->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            // Seats (null: open to every ticket holder, nothing to reserve).
            $table->unsignedInteger('capacity')->nullable();
            // Join online (shown to ticket holders only).
            $table->string('online_url', 500)->nullable();
            $table->unsignedBigInteger('created_by')->default(0);
            $table->unsignedBigInteger('updated_by')->default(0);
            $table->timestamps();
            $table->index(['event_id', 'starts_at']);
        });

        Schema::create('event_session_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('event_sessions')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
            // The registrant and some of their guests.
            $table->unsignedSmallInteger('seats')->default(1);
            // At the session's door.
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamps();
            $table->unique(['session_id', 'registration_id']);
        });

        Schema::create('event_day_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('day_id')->constrained('event_days')->cascadeOnDelete();
            $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
            $table->timestamp('checked_in_at');
            $table->unsignedBigInteger('checked_in_by')->nullable();
            $table->timestamps();
            $table->unique(['day_id', 'registration_id']);
        });

        Schema::table('events', function (Blueprint $table) {
            // The registration form asks "Which days will you come?".
            $table->boolean('ask_days')->default(false)->after('features');
        });

        Schema::table('event_registrations', function (Blueprint $table) {
            // The days chosen (event_days ids); null: every day.
            $table->json('days')->nullable()->after('people');
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', fn (Blueprint $table) => $table->dropColumn('days'));
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('ask_days'));
        Schema::dropIfExists('event_day_checkins');
        Schema::dropIfExists('event_session_reservations');
        Schema::dropIfExists('event_sessions');
        Schema::dropIfExists('event_rooms');
        Schema::dropIfExists('event_days');
    }
};
