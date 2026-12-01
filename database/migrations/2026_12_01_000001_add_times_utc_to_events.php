<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Event times (start, end, registration closing) are stored in UTC from now on,
 * like every other time, and shown in each viewer's own time zone.
 *
 * times_utc: whether this event's times are in UTC. New events: yes. Events made
 * before are marked "no" (their times were stored as typed, in the app's local
 * time); nothing else about them changes here. Convert them once with
 *
 *     php artisan event:times-to-utc Asia/Kolkata
 *
 * (the zone they were typed in), which marks each one as it goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('events') || Schema::hasColumn('events', 'times_utc')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            $table->boolean('times_utc')->default(true)->after('registration_closes_at');
        });
        // Events made before: still as typed, until event:times-to-utc converts them.
        DB::table('events')->update(['times_utc' => false]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'times_utc')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropColumn('times_utc');
            });
        }
    }
};
