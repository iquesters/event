<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Screens: an event's screen for the hall (its secret address and settings),
     * and the feedback people agreed to show on it (the live feedback wall).
     * Only adds columns: nothing already there changes.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('events', 'screen_key')) {
            Schema::table('events', function (Blueprint $table) {
                // The screen's address (/screen/{key}): no sign-in, so a long random key.
                $table->string('screen_key', 32)->nullable()->unique()->after('features');
                // Its settings: the welcome line, slides, what it shows, approve first.
                $table->json('screen')->nullable()->after('screen_key');
            });
        }

        if (! Schema::hasColumn('event_feedback_responses', 'wall')) {
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                // The person agreed to show their comment on the event's screen.
                $table->boolean('wall')->default(false)->after('anonymous');
                // waiting (to be approved) | shown | hidden; null: not for the wall.
                $table->string('wall_status', 16)->nullable()->after('wall');
                $table->index(['event_id', 'wall_status']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_feedback_responses', 'wall')) {
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->dropIndex(['event_id', 'wall_status']);
                $table->dropColumn(['wall', 'wall_status']);
            });
        }
        if (Schema::hasColumn('events', 'screen_key')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropUnique(['screen_key']);
                $table->dropColumn(['screen_key', 'screen']);
            });
        }
    }
};
