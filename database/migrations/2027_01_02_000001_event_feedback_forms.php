<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Foundation\Database\SchemaHardening;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Uid;

return new class extends Migration
{
    private const QUESTIONS = 'event_feedback_questions';

    private const RESPONSES = 'event_feedback_responses';

    /** One response for each person and event, until now. */
    private const ONCE = 'event_feedback_responses_event_id_user_id_unique';

    /** The new indexes of the responses. */
    private const INDEXES = [
        'event_feedback_responses_form_completed_index' => ['event_feedback_form_id', 'completed_at'],
        'event_feedback_responses_matched_user_id_index' => ['matched_user_id'],
        'event_feedback_responses_user_id_index' => ['user_id'],
        'event_feedback_responses_event_id_index' => ['event_id'],
    ];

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

        // Each step by itself: a stop halfway keeps what was done until then, and it must be able to go on.
        SchemaHardening::addColumns(self::QUESTIONS, fn (Blueprint $table) => $table->unsignedBigInteger('event_feedback_form_id')->nullable()->after('event_id'));
        $this->formKey(self::QUESTIONS);

        SchemaHardening::addColumns(self::RESPONSES, function (Blueprint $table) {
            $table->unsignedBigInteger('event_feedback_form_id')->nullable()->after('event_id');
            // The account with the email or mobile typed: not proven, so never in user_id.
            $table->unsignedBigInteger('matched_user_id')->nullable()->after('user_id');
            $table->string('email')->nullable()->after('matched_user_id');
            $table->string('phone', 32)->nullable()->after('email');
            // Empty: not finished.
            $table->dateTime('completed_at')->nullable()->after('wall_status');
        });
        // Only someone who was signed in.
        Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable()->change());
        foreach (self::INDEXES as $name => $columns) {
            if (! Schema::hasIndex(self::RESPONSES, $name)) {
                Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->index($columns, $name));
            }
        }
        $this->formKey(self::RESPONSES);
        // Last: the event's foreign key needs an index of its own (above) before this one goes.
        if (Schema::hasIndex(self::RESPONSES, self::ONCE)) {
            Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->dropUnique(self::ONCE));
        }

        $this->firstForms();
    }

    /** Their form, as a foreign key. */
    private function formKey(string $table): void
    {
        if (! $this->hasFormKey($table)) {
            Schema::table($table, fn (Blueprint $t) => $t->foreign('event_feedback_form_id')->references('id')->on('event_feedback_forms')->cascadeOnDelete());
        }
    }

    private function hasFormKey(string $table): bool
    {
        return in_array(['event_feedback_form_id'], array_column(Schema::getForeignKeys($table), 'columns'), true);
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

    /** What the tables before can't hold goes: responses of people not signed in, and all but one of the same person (their first finished one, if any). */
    public function down(): void
    {
        // As in up(): each step by itself.
        if (! Schema::hasIndex(self::RESPONSES, self::ONCE)) {
            DB::table(self::RESPONSES)->whereNull('user_id')->delete();
            $kept = DB::table(self::RESPONSES)->groupBy('event_id', 'user_id')
                ->selectRaw('coalesce(min(case when completed_at is not null then id end), min(id)) as id')->pluck('id');
            DB::table(self::RESPONSES)->whereNotIn('id', $kept)->delete();
            Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->unique(['event_id', 'user_id'], self::ONCE));
        }
        foreach ([self::QUESTIONS, self::RESPONSES] as $of) {
            if ($this->hasFormKey($of)) {
                Schema::table($of, fn (Blueprint $table) => $table->dropForeign(['event_feedback_form_id']));
            }
        }
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex(self::RESPONSES, $name)) {
                Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
        Schema::table(self::RESPONSES, fn (Blueprint $table) => $table->unsignedBigInteger('user_id')->nullable(false)->change());
        foreach ([self::QUESTIONS => ['event_feedback_form_id'], self::RESPONSES => ['event_feedback_form_id', 'matched_user_id', 'email', 'phone', 'completed_at']] as $of => $columns) {
            if ($there = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($of, $column)))) {
                Schema::table($of, fn (Blueprint $table) => $table->dropColumn($there));
            }
        }
        foreach (['event_feedback_response_metas', 'event_feedback_form_metas', 'event_feedback_forms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
