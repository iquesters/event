<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a comment stands on the event's screen with the person's name and picture. Not so for the
 * comments there are already: those people were asked about their name only, never about their picture.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('event_feedback_responses', 'wall_name')) {
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->boolean('wall_name')->default(false)->after('wall');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_feedback_responses', 'wall_name')) {
            // The version before shows the name of everyone who isn't anonymous, also of who didn't want it on the screen.
            DB::table('event_feedback_responses')->where('wall', true)->where('wall_name', false)->update(['anonymous' => true]);
            Schema::table('event_feedback_responses', fn (Blueprint $table) => $table->dropColumn('wall_name'));
        }
    }
};
