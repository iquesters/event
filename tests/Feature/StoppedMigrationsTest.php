<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Testing\StopsMigrations;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_registrations(): void
    {
        $migration = $this->migration('2026_12_22_000002_registration_people_days_edits_tables');
        $migration->down();
        $event = $this->oldRow('events', []);
        $day = $this->oldRow('event_days', ['event_id' => $event]);
        $people = [
            ['role' => 'registrant', 'name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '+919800000001', 'meal' => 'veg', 'member_details' => ['summary' => 'Batch 1998']],
            // Longer than its column, and a list where a text belongs.
            ['role' => 'guest', 'name' => 'Ravi', 'phone' => str_repeat('9', 60), 'relation' => ['friend'], 'meal_price' => 150],
        ];
        $edits = [['at' => '2026-12-01T10:00:00+05:30', 'by' => 5, 'by_name' => 'Asha', 'admin' => false, 'changes' => ['Guest 1 meal: Veg']], ['at' => 'no date', 'changes' => ['Seat']]];
        $id = $this->oldRow('event_registrations', ['event_id' => $event, 'people' => json_encode($people), 'days' => json_encode([$day]), 'edit_history' => json_encode($edits)]);

        $this->stopAndRunAgain($migration, '/drop.*`people`/');
        $rows = DB::table('event_registration_people')->where('registration_id', $id)->orderBy('position')->get();
        $this->assertSame(['Asha', 'Ravi'], $rows->pluck('name')->all());
        $this->assertSame([40, null], [strlen($rows[1]->phone), $rows[1]->relation]);
        $this->assertSame(['member_details.summary' => 'Batch 1998'], DB::table('event_registration_person_metas')->where('ref_parent', $rows[0]->id)->pluck('meta_value', 'meta_key')->all());
        $this->assertSame(0, DB::table('event_registration_person_metas')->whereNull('created_by')->count());
        $this->assertSame(1, DB::table('event_registration_days')->where('registration_id', $id)->count());
        $changes = DB::table('event_registration_edits')->where('registration_id', $id)->orderBy('id')->get();
        $this->assertSame(['Guest 1 meal: Veg', 'Seat'], $changes->pluck('what_changed')->all());
        $this->assertSame('2026-12-01 04:30:00', (string) $changes[0]->created_at);

        $migration->down();
        $back = json_decode(DB::table('event_registrations')->where('id', $id)->value('people'), true);
        $this->assertSame(['Asha', 'Batch 1998', 'Ravi'], [$back[0]['name'], $back[0]['member_details']['summary'], $back[1]['name']]);
        $migration->up();
    }

    public function test_event_settings_and_stages(): void
    {
        $settings = $this->migration('2026_12_22_000001_event_settings_to_columns');
        $settings->down();
        $event = $this->oldRow('events', ['paid_settings' => json_encode(['child_age' => 7, 'tickets' => [['product_id' => 3, 'name' => 'Entry', 'price' => 500]]]), 'screen' => json_encode(['slides' => [['title' => 'Welcome']]])]);
        $this->stopAndRunAgain($settings, '/drop.*`paid_settings`/');
        $this->assertSame(7, (int) DB::table('events')->where('id', $event)->value('child_age'));
        $this->assertSame(['Entry'], DB::table('event_tickets')->where('event_id', $event)->pluck('name')->all());
        $this->assertSame(['Welcome'], DB::table('event_screen_slides')->where('event_id', $event)->pluck('title')->all());

        $stages = $this->migration('2026_12_22_000003_venue_stages_table');
        $stages->down();
        $venue = $this->oldRow('event_venues', ['plans' => json_encode(['Concert' => ['stage' => ['x' => 10, 'y' => 2]]])]);
        $this->stopAndRunAgain($stages, '/drop.*`plans`/');
        $this->assertSame(['Concert'], DB::table('event_venue_stages')->where('venue_id', $venue)->pluck('arrangement')->all());
    }

    public function test_running_the_agenda(): void
    {
        $agenda = $this->migration('2026_12_28_000002_add_agenda_to_event_agenda_sessions');
        // Stopped between a column and its key.
        foreach (['/add constraint `event_agenda_sessions_status_foreign`/', '/add unique `events_agenda_key_unique`/'] as $at) {
            $agenda->down();
            $this->stopAndRunAgain($agenda, $at);
            $this->assertContains(['status'], array_column(Schema::getForeignKeys('event_agenda_sessions'), 'columns'));
            $this->assertTrue(Schema::hasIndex('events', ['agenda_key'], 'unique'));
        }
    }

    public function test_feedback_forms(): void
    {
        $forms = $this->migration('2027_01_02_000001_event_feedback_forms');
        $forms->down();
        $event = $this->oldRow('events', []);
        $this->oldRow('event_feedback_questions', ['event_id' => $event]);
        foreach ([5, 6] as $user) {
            $this->oldRow('event_feedback_responses', ['event_id' => $event, 'user_id' => $user, 'created_at' => '2026-12-01 10:00:00']);
        }
        $users = fn () => DB::table('event_feedback_responses')->where('event_id', $event)->orderBy('id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        // Stopped after the columns, between two indexes, and before the last table change.
        foreach (['/modify `user_id`/', '/add index `event_feedback_responses_user_id_index`/', '/drop index `event_feedback_responses_event_id_user_id_unique`/'] as $at) {
            $this->stopAndRunAgain($forms, $at);
            $form = DB::table('event_feedback_forms')->where('event_id', $event)->sole();
            $this->assertSame([$form->id], DB::table('event_feedback_questions')->where('event_id', $event)->pluck('event_feedback_form_id')->all());
            $this->assertSame([5, 6], $users());
            $this->assertSame(2, DB::table('event_feedback_responses')->where('event_feedback_form_id', $form->id)->where('completed_at', '2026-12-01 10:00:00')->count());
            $this->assertFalse(Schema::hasIndex('event_feedback_responses', ['event_id', 'user_id'], 'unique'));
            $this->assertContains(['event_feedback_form_id'], array_column(Schema::getForeignKeys('event_feedback_responses'), 'columns'));

            // Back: a guest's and a second one of the same person have no place there.
            foreach ([null, 5] as $user) {
                $this->oldRow('event_feedback_responses', ['event_id' => $event, 'event_feedback_form_id' => $form->id, 'user_id' => $user]);
            }
            $this->stopAndRunAgain($forms, '/drop index `event_feedback_responses_user_id_index`/', 'down');
            $this->assertSame([5, 6], $users());
            $this->assertTrue(Schema::hasIndex('event_feedback_responses', ['event_id', 'user_id'], 'unique'));
            $this->assertFalse(Schema::hasTable('event_feedback_forms') || Schema::hasColumn('event_feedback_responses', 'email'));
        }
        $forms->up();
    }

    public function test_going_back_keeps_the_finished_feedback_of_a_person(): void
    {
        $event = $this->oldRow('events', []);
        $ids = array_map(fn (array $row) => $this->oldRow('event_feedback_responses', ['event_id' => $event, 'user_id' => $row[0], 'completed_at' => $row[1]]), [
            [5, null], [5, '2027-01-03 10:00:00'], [5, '2027-01-03 11:00:00'], [6, null], [6, null],
        ]);
        $forms = $this->migration('2027_01_02_000001_event_feedback_forms');
        $forms->down();
        $this->assertSame([$ids[1], $ids[3]], DB::table('event_feedback_responses')->where('event_id', $event)->orderBy('id')->pluck('id')->all());
        $forms->up();
    }

    public function test_rating_looks_and_names_on_the_screen_on_old_rows(): void
    {
        $event = $this->oldRow('events', []);
        $rating = $this->oldRow('event_feedback_questions', ['event_id' => $event, 'type' => 'rating']);
        $text = $this->oldRow('event_feedback_questions', ['event_id' => $event, 'type' => 'text']);
        $comment = $this->oldRow('event_feedback_responses', ['event_id' => $event, 'user_id' => 5, 'wall' => true]);
        $looks = $this->migration('2027_01_02_000002_add_rating_style_to_event_feedback_questions');
        $names = $this->migration('2027_01_02_000003_add_wall_name_to_event_feedback_responses');

        $looks->down();
        $names->down();
        $this->assertFalse(Schema::hasColumn('event_feedback_questions', 'rating_style') || Schema::hasColumn('event_feedback_responses', 'wall_name'));
        // The version before would say the name.
        $this->assertSame(1, (int) DB::table('event_feedback_responses')->where('id', $comment)->value('anonymous'));

        $this->stopAndRunAgain($looks, '/^update `event_feedback_questions`/');
        $this->assertSame([$rating => 'stars', $text => null], DB::table('event_feedback_questions')->where('event_id', $event)->orderBy('id')->pluck('rating_style', 'id')->all());

        // Twice: the second time there is nothing to do. Nobody was asked about their picture.
        $names->up();
        $names->up();
        $this->assertSame([1, 0], [(int) DB::table('event_feedback_responses')->where('id', $comment)->value('wall'), (int) DB::table('event_feedback_responses')->where('id', $comment)->value('wall_name')]);
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
