<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Any venue's real layout: each block (zone) may be placed on its floor's plan (x, y in seat
 * widths from the plan's top-left; null: placed by itself, as before), turned at an angle,
 * with rows starting further in (row_offsets "B: 1; C-D: 2") and straight or curved rows; each
 * arrangement of the venue may say where its stage is (plans: arrangement => stage). Columns
 * are only added: the venues there are keep their layout.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_venue_zones') && ! Schema::hasColumn('event_venue_zones', 'pos_x')) {
            Schema::table('event_venue_zones', function (Blueprint $table) {
                $table->decimal('pos_x', 8, 1)->nullable()->after('row_categories');
                $table->decimal('pos_y', 8, 1)->nullable()->after('pos_x');
                $table->smallInteger('angle')->nullable()->after('pos_y');
                $table->string('row_offsets', 500)->nullable()->after('angle');
                $table->string('curve', 10)->nullable()->after('row_offsets');
            });
        }
        if (Schema::hasTable('event_venues') && ! Schema::hasColumn('event_venues', 'plans')) {
            Schema::table('event_venues', function (Blueprint $table) {
                $table->json('plans')->nullable()->after('maps_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_venues', 'plans')) {
            Schema::table('event_venues', fn (Blueprint $table) => $table->dropColumn('plans'));
        }
        if (Schema::hasColumn('event_venue_zones', 'pos_x')) {
            Schema::table('event_venue_zones', fn (Blueprint $table) => $table->dropColumn(['pos_x', 'pos_y', 'angle', 'row_offsets', 'curve']));
        }
    }
};
