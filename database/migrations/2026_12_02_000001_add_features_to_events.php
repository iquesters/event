<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The feature packs an event uses (Support\EventFeatures): a list of pack keys,
 * e.g. ["schedule", "screens"]. Core is always on and never stored.
 *
 * Existing events get nothing here (null = Core only), so they work exactly as
 * before; no data is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('events') || Schema::hasColumn('events', 'features')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            $table->json('features')->nullable()->after('paid_settings');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'features')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropColumn('features');
            });
        }
    }
};
