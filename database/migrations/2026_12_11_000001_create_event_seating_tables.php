<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Saved venues with their zones (numbered seats or open), and who has which place at an event. */
    public function up(): void
    {
        Schema::create('event_venues', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->string('name');
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('maps_url', 500)->nullable();
            $table->string('status', 16)->default('active');
            $table->unsignedBigInteger('created_by')->default(0);
            $table->unsignedBigInteger('updated_by')->default(0);
            $table->timestamps();
        });

        Schema::create('event_venue_zones', function (Blueprint $table) {
            $table->id();
            $table->uuid('uid')->unique();
            $table->foreignId('venue_id')->constrained('event_venues')->cascadeOnDelete();
            $table->string('name', 80);
            // The entrance people of this zone use (e.g. "Gate 2").
            $table->string('gate', 80)->nullable();
            // numbered (seats by row and number) | open (so many people, no seat numbers)
            $table->string('kind', 16)->default('numbered');
            $table->unsignedInteger('capacity')->nullable();
            // Numbered: "A-C: 10" lines, the seats an aisle comes after, the seats kept back.
            $table->text('rows')->nullable();
            $table->string('aisles', 100)->nullable();
            $table->text('blocked')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('event_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignId('zone_id')->constrained('event_venue_zones')->cascadeOnDelete();
            // Null in an open zone.
            $table->string('seat_row', 8)->nullable();
            $table->unsignedSmallInteger('seat_number')->nullable();
            // Whose it is: a registration's person (0 = the registrant, 1 = the first guest…) …
            $table->foreignId('registration_id')->nullable()->constrained('event_registrations')->cascadeOnDelete();
            $table->unsignedSmallInteger('person')->nullable();
            // … or kept for a few minutes while someone registers.
            $table->unsignedBigInteger('held_by')->nullable();
            $table->timestamp('held_until')->nullable();
            $table->timestamps();

            // Nobody gets a seat someone else has.
            $table->unique(['event_id', 'zone_id', 'seat_row', 'seat_number'], 'event_places_seat_unique');
        });

        Schema::table('events', function (Blueprint $table) {
            // The saved venue people choose seats at (null: no seating). Which ticket each zone is for: paid_settings tickets[].zone.
            $table->foreignId('venue_id')->nullable()->after('features')->constrained('event_venues')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('venue_id');
        });
        Schema::dropIfExists('event_places');
        Schema::dropIfExists('event_venue_zones');
        Schema::dropIfExists('event_venues');
    }
};
