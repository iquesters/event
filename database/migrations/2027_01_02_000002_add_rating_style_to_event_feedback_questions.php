<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** How a rating question looks: stars (as all of them so far), emoji, numbers or words. Empty: not a rating. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('event_feedback_questions', 'rating_style')) {
            Schema::table('event_feedback_questions', function (Blueprint $table) {
                $table->string('rating_style', 16)->nullable()->after('type');
            });
        }
        // By itself: it may have stopped just after the column was made.
        DB::table('event_feedback_questions')->where('type', 'rating')->whereNull('rating_style')->update(['rating_style' => 'stars']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_feedback_questions', 'rating_style')) {
            Schema::table('event_feedback_questions', fn (Blueprint $table) => $table->dropColumn('rating_style'));
        }
    }
};
