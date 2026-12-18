<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venues as theatres are: each zone (a block) belongs to an arrangement of the
 * venue (Theatre, Round tables; empty: the venue's only one), stands on a floor
 * (Ground, Balcony; empty: one floor) at a side (left, centre, right; empty: the
 * whole width), and has a price category (VIP, Gold; rows may have their own).
 * A zone of round tables keeps its tables as rows ("1-10: 8"). An event uses
 * one arrangement of its venue. Columns are only added: nothing changes for the
 * venues there are (one arrangement, one floor, each zone the whole width).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_venue_zones') && ! Schema::hasColumn('event_venue_zones', 'arrangement')) {
            Schema::table('event_venue_zones', function (Blueprint $table) {
                $table->string('arrangement', 60)->nullable()->after('venue_id');
                $table->string('floor', 60)->nullable()->after('gate');
                $table->string('side', 10)->nullable()->after('floor');
                $table->string('category', 60)->nullable()->after('side');
                $table->string('row_categories', 500)->nullable()->after('blocked');
            });
        }
        if (Schema::hasTable('events') && ! Schema::hasColumn('events', 'venue_arrangement')) {
            Schema::table('events', function (Blueprint $table) {
                $table->string('venue_arrangement', 60)->nullable()->after('venue_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'venue_arrangement')) {
            Schema::table('events', fn (Blueprint $table) => $table->dropColumn('venue_arrangement'));
        }
        if (Schema::hasColumn('event_venue_zones', 'arrangement')) {
            Schema::table('event_venue_zones', fn (Blueprint $table) => $table->dropColumn(['arrangement', 'floor', 'side', 'category', 'row_categories']));
        }
    }
};
