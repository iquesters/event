<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Support\EventProducts;
use Iquesters\Event\Support\EventRegistrationEditor;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\Phone;

/** The forms of one event: built when they are opened, never saved as copies. */
class EventLiveFormsTest extends TestCase
{
    private const MIGRATION = __DIR__.'/../../database/migrations/2026_12_22_000010_remove_event_form_copies.php';

    private function event(array $values = []): Event
    {
        return Event::create($values + [
            'organisation_id' => $this->makeOrganisation()->id, 'title' => 'Picnic', 'starts_at' => now()->addMonth(),
            'status' => Event::STATUS_PUBLISHED, 'visibility' => Event::VISIBILITY_MEMBERS, 'registration_open' => true,
        ]);
    }

    private function paidEvent(): Event
    {
        $event = $this->event(['is_paid' => true]);
        EventProducts::sync($event, [['name' => 'Pass', 'price' => 400, 'for' => 'adults']]);

        return $event->fresh();
    }

    /** As the page's script asks for it. */
    private function asked(string $slug): array
    {
        return $this->getJson('/api/noauth/form/'.$slug)->assertOk()->json('response_schema.data') ?? [];
    }

    private function copies(Event $event): int
    {
        return DB::table('form_schemas')->where('slug', 'like', '%'.strtolower($event->uid))->count();
    }

    public function test_a_paid_events_forms_are_served_by_their_slugs_and_not_saved(): void
    {
        EventForms::syncAll();
        $event = $this->paidEvent();
        $this->actingAs($this->makeUser('super-admin'));

        $endpoints = [
            EventForms::paidRegistrationSlug($event) => '/events/{uid}/pay-register',
            EventForms::paidChangeSlug($event) => '/events/{uid}/pay-register/change',
            EventForms::addAttendeeSlug($event) => '/events/manage/{uid}/attendees',
            EventRegistrationEditor::slug($event) => '/events/{uid}/registration',
            EventRegistrationEditor::adminSlug($event) => '/events/manage/registrations/{uid}',
            EventForms::feedbackSlug($event) => '/events/{uid}/feedback',
        ];
        foreach ($endpoints as $slug => $endpoint) {
            $form = $this->asked($slug);
            $this->assertSame([$endpoint, $slug], [$form['endpoint'] ?? null, $form['schemaSlug'] ?? null], $slug);
        }
        // The free registration form isn't a paid event's.
        $this->assertNull($this->openedForm(EventForms::REGISTRATION.'-'.$event->uid));
        $this->get('/events/'.$event->uid)->assertOk();
        $this->get('/events/manage/'.$event->uid.'/attendees')->assertOk();
        $this->assertSame(0, $this->copies($event));

        // The shared forms whose slugs start the same are still the saved ones.
        $this->assertSame('/events/{uid}/register', $this->asked(EventForms::CANCEL_REGISTRATION)['endpoint']);
        $this->assertSame('/events/manage/feedback/{uid}/questions', $this->asked(EventForms::QUESTIONS)['endpoint']);
        // Free now: nothing to register for, but earlier people still correct their details.
        $event->forceFill(['is_paid' => false])->save();
        $this->assertNull($this->openedForm(EventForms::paidRegistrationSlug($event)));
        $this->assertNotNull($this->openedForm(EventRegistrationEditor::slug($event)));
    }

    public function test_a_changed_list_price_or_question_shows_the_next_time(): void
    {
        MasterList::seed(EventRegistration::RELATION_LIST, PersonGender::LIST, Phone::LIST);
        $event = $this->paidEvent();
        $slug = EventForms::paidRegistrationSlug($event);
        $before = collect($this->asked($slug)['fields']);
        $this->assertStringContainsString('₹400', $before->firstWhere('id', 'you')['description']);

        $id = fn (string $list, string $key) => MasterData::query()->where('key', $key)
            ->where('parent_id', MasterData::query()->where('key', $list)->where('parent_id', 0)->value('id'))->sole();
        $id(PersonGender::LIST, 'other')->update(['value' => 'Another']);
        $id(EventRegistration::RELATION_LIST, 'spouse')->update(['value' => 'Partner']);
        $id(Phone::LIST, 'IN')->update(['value' => 'Bharat']);
        \Iquesters\Commerce\Models\Product::query()->where('ref_type', EventProducts::REF_TYPE)->sole()->update(['price' => 450]);

        $fields = collect($this->asked($slug)['fields']);
        $this->assertStringContainsString('₹450', $fields->firstWhere('id', 'you')['description']);
        $this->assertSame(['male', 'female', 'other'], array_column($fields->firstWhere('id', 'gender')['options'], 'value'));
        $this->assertContains('Another', array_column($fields->firstWhere('id', 'gender')['options'], 'label'));
        $guest = collect($fields->firstWhere('id', 'guests')['fields']);
        $this->assertContains('Partner', array_column($guest->firstWhere('id', 'relation')['options'], 'label'));
        foreach ([$fields, $guest] as $list) {
            $this->assertContains('Bharat (+91)', array_column($list->firstWhere('id', 'phone_code')['options'], 'label'));
        }
        $this->assertSame($before->pluck('id')->all(), $fields->pluck('id')->all());

        $form = $event->feedbackForms()->create(['title' => 'Feedback', 'status' => EventFeedbackForm::OPEN]);
        $question = $form->questions()->create(['event_id' => $event->id, 'title' => 'How was it?', 'type' => EventFeedbackQuestion::TYPE_TEXT, 'sort' => 10]);
        $this->assertSame('How was it?', $this->asked(EventForms::feedbackSlug($event))['fields'][0]['label']);
        $question->update(['title' => 'What did you like?']);
        $this->assertSame('What did you like?', $this->asked(EventForms::feedbackSlug($event))['fields'][0]['label']);
    }

    public function test_a_free_event_has_its_own_registration_form_only_when_it_asks_more(): void
    {
        $plain = $this->event();
        $food = $this->event(['title' => 'Lunch', 'meal_mode' => EventMeals::INCLUDED, 'location_type' => 'in_person']);

        $this->assertSame(EventForms::REGISTRATION, EventForms::registrationFormFor($plain));
        $this->assertNull($this->openedForm(EventForms::REGISTRATION.'-'.$plain->uid));
        $slug = EventForms::registrationFormFor($food);
        $this->assertSame(EventForms::REGISTRATION.'-'.strtolower($food->uid), $slug);
        $this->assertGreaterThan(2, count($this->asked($slug)['fields']));
        $this->assertSame(0, $this->copies($food));
    }

    public function test_the_saved_copies_go_and_can_be_brought_back(): void
    {
        EventForms::syncAll();
        $event = $this->paidEvent();
        $event->feedbackForms()->create(['title' => 'Feedback', 'status' => EventFeedbackForm::OPEN])
            ->questions()->create(['event_id' => $event->id, 'title' => 'How was it?', 'type' => EventFeedbackQuestion::TYPE_TEXT, 'sort' => 10]);
        $shared = DB::table('form_schemas')->orderBy('slug')->pluck('slug')->all();
        $migration = require self::MIGRATION;

        $migration->down();
        $this->assertSame(6, $this->copies($event));
        $saved = json_decode((string) DB::table('form_schemas')->where('slug', EventForms::paidRegistrationSlug($event))->value('schema'), true);
        $this->assertEquals($this->openedForm(EventForms::paidRegistrationSlug($event)), $saved);
        $this->assertSame(0, DB::table('form_schemas')->where('slug', EventForms::feedbackSlug($event))->value('created_by'));

        $migration->up();
        $this->assertSame($shared, DB::table('form_schemas')->orderBy('slug')->pluck('slug')->all());
    }
}
