<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Whether a comment stands on the event's screen with the person's name. So far the form said it does. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('event_feedback_responses', 'wall_name')) {
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->boolean('wall_name')->default(false)->after('wall');
            });
        }
        // By itself: it may have stopped just after the column was made.
        DB::table('event_feedback_responses')->where('wall', true)->update(['wall_name' => true]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_feedback_responses', 'wall_name')) {
            Schema::table('event_feedback_responses', fn (Blueprint $table) => $table->dropColumn('wall_name'));
        }
    }
};
