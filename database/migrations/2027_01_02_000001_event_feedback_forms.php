<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Uid;

return new class extends Migration
{
    /**
     * An event can have several feedback forms, and nobody has to sign in to answer: a response
     * has its form, the email and mobile typed, and when it was finished. The same person may
     * answer more than once. Today's questions and responses go into a first form, "Feedback".
     *
     * event_id stays on the questions and responses too: the version before this one reads it
     * while a deploy runs.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_feedback_forms')) {
            Schema::create('event_feedback_forms', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->string('title');
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedInteger('sort')->default(0);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        foreach (['event_feedback_form_metas' => 'event_feedback_forms', 'event_feedback_response_metas' => 'event_feedback_responses'] as $metas => $of) {
            if (Schema::hasTable($metas)) {
                continue;
            }
            Schema::create($metas, function (Blueprint $table) use ($of) {
                $table->id();
                $table->foreignId('ref_parent')->constrained($of)->cascadeOnDelete();
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['ref_parent', 'meta_key']);
            });
        }

        if (! Schema::hasColumn('event_feedback_questions', 'event_feedback_form_id')) {
            Schema::table('event_feedback_questions', function (Blueprint $table) {
                $table->foreignId('event_feedback_form_id')->nullable()->after('event_id')->constrained('event_feedback_forms')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('event_feedback_responses', 'event_feedback_form_id')) {
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->foreignId('event_feedback_form_id')->nullable()->after('event_id')->constrained('event_feedback_forms')->cascadeOnDelete();
                // Only someone who was signed in.
                $table->unsignedBigInteger('user_id')->nullable()->change();
                // The account with the email or mobile typed: not proven, so never in user_id.
                $table->unsignedBigInteger('matched_user_id')->nullable()->after('user_id')->index();
                $table->string('email')->nullable()->after('matched_user_id');
                $table->string('phone', 32)->nullable()->after('email');
                // Empty: not finished.
                $table->dateTime('completed_at')->nullable()->after('wall_status');
                $table->index(['event_feedback_form_id', 'completed_at'], 'event_feedback_responses_form_completed_index');
                $table->index('user_id');
                // The event's foreign key needs an index of its own before the unique one goes.
                $table->index('event_id');
            });
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->dropUnique(['event_id', 'user_id']);
            });
        }

        $this->firstForms();
    }

    /** One open form for each event that has questions or responses without one. */
    private function firstForms(): void
    {
        $events = DB::table('event_feedback_questions')->whereNull('event_feedback_form_id')->distinct()->pluck('event_id')
            ->merge(DB::table('event_feedback_responses')->whereNull('event_feedback_form_id')->distinct()->pluck('event_id'))
            ->unique();
        if ($events->isEmpty()) {
            return;
        }

        $open = MasterList::id(EventFeedbackForm::STATUS_LIST, EventFeedbackForm::OPEN);
        foreach ($events as $eventId) {
            DB::transaction(function () use ($eventId, $open) {
                $form = DB::table('event_feedback_forms')->insertGetId([
                    'uid' => Uid::make(),
                    'event_id' => $eventId,
                    'title' => EventFeedbackForm::FIRST_TITLE,
                    'status' => $open,
                    'sort' => 10,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + Author::system());
                DB::table('event_feedback_questions')->where('event_id', $eventId)->whereNull('event_feedback_form_id')->update(['event_feedback_form_id' => $form]);
                DB::table('event_feedback_responses')->where('event_id', $eventId)->whereNull('event_feedback_form_id')
                    ->update(['event_feedback_form_id' => $form, 'completed_at' => DB::raw('created_at')]);
            });
        }
    }

    /** What the tables before can't hold goes: responses of people not signed in, and a second one of the same person. */
    public function down(): void
    {
        if (Schema::hasColumn('event_feedback_responses', 'event_feedback_form_id')) {
            DB::table('event_feedback_responses')->whereNull('user_id')->delete();
            $first = DB::table('event_feedback_responses')->groupBy('event_id', 'user_id')->selectRaw('min(id) as id')->pluck('id');
            DB::table('event_feedback_responses')->whereNotIn('id', $first)->delete();

            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->unique(['event_id', 'user_id']);
            });
            Schema::table('event_feedback_responses', function (Blueprint $table) {
                $table->dropForeign(['event_feedback_form_id']);
                $table->dropIndex('event_feedback_responses_form_completed_index');
                $table->dropIndex(['user_id']);
                $table->dropIndex(['event_id']);
                $table->dropIndex(['matched_user_id']);
                $table->dropColumn(['event_feedback_form_id', 'matched_user_id', 'email', 'phone', 'completed_at']);
                $table->unsignedBigInteger('user_id')->nullable(false)->change();
            });
        }
        if (Schema::hasColumn('event_feedback_questions', 'event_feedback_form_id')) {
            Schema::table('event_feedback_questions', function (Blueprint $table) {
                $table->dropConstrainedForeignId('event_feedback_form_id');
            });
        }
        foreach (['event_feedback_response_metas', 'event_feedback_form_metas', 'event_feedback_forms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
