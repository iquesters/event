<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\FeedbackPerson;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\Fixtures\User;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Support\ConfProvider;
use Laravel\Sanctum\Sanctum;

/** Feedback from anyone, page by page (PublicFeedbackApiController, FeedbackFlow), what protects it, and the organiser's lists. */
class PublicFeedbackApiTest extends TestCase
{
    use WithCrew;

    private const API = '/api/event/v1/public/feedback/';

    private const DATA = 'response_schema.data';

    private Event $event;

    private EventFeedbackForm $form;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        $this->event = $this->makeEvent($this->club, ['type' => 'Reunion', 'starts_at' => now()->subHour(), 'feedback_enabled' => true]);
        FeedbackPresets::apply($this->event);
        $this->form = $this->event->feedbackForms()->sole()->setRelation('event', $this->event);
    }

    /** The first page: the response's [uid, token]. */
    private function start(array $data = [], ?EventFeedbackForm $form = null): array
    {
        $answer = $this->postJson(self::API.($form ?? $this->form)->uid.'/responses', $data + ['email' => 'Asha@Example.test', 'consent' => true])->assertCreated()->json(self::DATA);

        return [$answer['uid'], $answer['token']];
    }

    private function send(array $mine, string $method, string $path = '', array $data = []): TestResponse
    {
        return $this->json($method, self::API.'responses/'.$mine[0].$path, $data, ['X-Feedback-Token' => $mine[1]]);
    }

    private function phone(array $mine, string $number = '9800000077'): TestResponse
    {
        return $this->send($mine, 'PATCH', '', ['phone_code' => '+91', 'phone' => $number]);
    }

    private function answerAll(array $mine, string $comment = 'Loved it'): void
    {
        foreach ($this->form->questions()->get() as $question) {
            $value = [EventFeedbackQuestion::TYPE_RATING => '4', EventFeedbackQuestion::TYPE_YES_NO => '1', EventFeedbackQuestion::TYPE_TEXT => $comment][$question->type];
            $this->send($mine, 'PUT', '/answers/'.$question->id, ['value' => $value])->assertOk();
        }
    }

    private function response(array $mine): EventFeedbackResponse
    {
        return EventFeedbackResponse::query()->with(['metas', 'answers'])->where('uid', $mine[0])->firstOrFail();
    }

    private function account(string $email, string $phone, string $name)
    {
        $user = $this->makeUser();
        $user->forceFill(['name' => $name, 'email' => $email, 'phone' => $phone])->save();

        return $user;
    }

    public function test_someone_without_an_account_answers_page_by_page_and_every_page_is_saved(): void
    {
        $this->getJson(self::API.$this->form->uid)->assertOk()
            ->assertJsonPath(self::DATA.'.open', true)->assertJsonPath(self::DATA.'.step', 'email')->assertJsonPath(self::DATA.'.name', null)
            ->assertJsonPath(self::DATA.'.event.cover_url', $this->event->coverUrl())
            ->assertJsonPath(self::DATA.'.pages.consent.0.label', 'I agree to the Terms and Privacy Notice. My details are collected on behalf of '.$this->club->name.'.')->assertJsonCount(6, self::DATA.'.questions');
        // The event's own uid: its first open form.
        $this->getJson(self::API.$this->event->uid)->assertOk()->assertJsonPath(self::DATA.'.form', $this->form->uid);

        $mine = $this->start();
        $response = $this->response($mine);
        $this->assertSame(['asha@example.test', null, $this->form->id], [$response->email, $response->completed_at, $response->event_feedback_form_id]);
        $this->assertSame('127.0.0.1', $response->getMeta(EventFeedbackResponse::IP_ADDRESS));
        $this->assertNotEmpty($response->getMeta(EventFeedbackResponse::CONSENT_AT));

        $this->phone($mine)->assertOk()->assertJsonPath(self::DATA.'.step', 'name');
        $this->send($mine, 'PATCH', '', ['name' => "  Asha \n Rao "])->assertOk()->assertJsonPath(self::DATA.'.step', 'questions')->assertJsonPath(self::DATA.'.name', 'Asha Rao');

        $questions = $this->form->questions()->get();
        $this->send($mine, 'PUT', '/answers/'.$questions[0]->id, ['value' => '3'])->assertOk();
        // Opened again in the same tab: where they were.
        $this->send($mine, 'GET')->assertOk()->assertJsonPath(self::DATA.'.answers.'.$questions[0]->id, '3');
        $this->send($mine, 'POST', '/submit')->assertStatus(422)->assertJsonValidationErrors('q'.$questions[1]->id, 'response_schema.errors');

        $this->answerAll($mine);
        $this->send($mine, 'PUT', '/answers/'.$questions[5]->id, ['skip' => true])->assertOk();
        $this->send($mine, 'POST', '/submit')->assertOk();

        $response = $this->response($mine);
        $this->assertTrue($response->isFinished());
        $this->assertSame([4, 5], [$response->answers->firstWhere('event_feedback_question_id', $questions[0]->id)->rating, $response->answers->filter->isGiven()->count()]);
        // Finished: nobody can change it, also with the token; and no account was made.
        $this->assertNull($response->getMeta(EventFeedbackResponse::KEY_HASH));
        $this->send($mine, 'PUT', '/answers/'.$questions[0]->id, ['value' => '1'])->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'asha@example.test']);
        // The same person may send another one.
        $this->assertNotSame($mine[0], $this->start()[0]);
    }

    public function test_a_name_is_not_asked_and_is_said_only_when_email_and_mobile_are_one_accounts(): void
    {
        $this->account('rahul@example.test', '+919800000001', 'Rahul Sen');
        $this->account('mira@example.test', '+919800000002', 'Mira Das');

        // Typed: email, mobile, the next page, the name in the greeting. One of them alone goes on as
        // without an account: else anyone could find out who has one.
        foreach ([
            ['rahul@example.test', '9800000001', 'questions', 'Rahul Sen'],
            ['rahul@example.test', '9800000002', 'name', null],
            ['rahul@example.test', '9800000099', 'name', null],
            ['nobody@example.test', '9800000002', 'name', null],
            ['nobody@example.test', '9800000099', 'name', null],
        ] as [$email, $phone, $step, $name]) {
            $mine = $this->start(['email' => $email]);
            $this->phone($mine, $phone)->assertOk()->assertJsonPath(self::DATA.'.step', $step)->assertJsonPath(self::DATA.'.name', $name);
            $this->send($mine, 'PATCH', '', ['name' => 'Asha Rao'])->assertStatus($step === 'name' ? 200 : 422);
        }
        // The organiser still sees who a mobile belongs to, once that person is registered.
        $mine = $this->start(['email' => 'nobody@example.test']);
        $this->phone($mine, '9800000002');
        $this->registered($this->event, ['user_id' => $this->response($mine)->matched_user_id]);
        $this->assertSame('Mira Das', FeedbackPerson::at($this->event)->name($this->response($mine)));
        // The first page says nothing about an account.
        $this->postJson(self::API.$this->form->uid.'/responses', ['email' => 'rahul@example.test', 'consent' => true])->assertJsonPath(self::DATA.'.step', 'phone')->assertJsonPath(self::DATA.'.name', null);
    }

    public function test_someone_signed_in_starts_with_the_questions(): void
    {
        $user = $this->account('rahul@example.test', '+919800000001', 'Rahul Sen');
        Sanctum::actingAs($user);
        $this->getJson(self::API.$this->form->uid)->assertJsonPath(self::DATA.'.step', 'questions')->assertJsonPath(self::DATA.'.name', 'Rahul Sen');
        $mine = $this->start(['email' => 'someone.else@example.test']);
        $this->answerAll($mine);
        $this->send($mine, 'POST', '/submit')->assertOk();
        $this->assertSame([$user->id, null], [(int) $this->response($mine)->user_id, $this->response($mine)->email]);

        // Without a mobile in the account: only that is asked.
        Sanctum::actingAs($this->makeUser());
        $this->getJson(self::API.$this->form->uid)->assertJsonPath(self::DATA.'.step', 'phone');
    }

    public function test_the_checkbox_is_needed_and_wrong_values_are_refused(): void
    {
        $post = fn (array $data) => $this->postJson(self::API.$this->form->uid.'/responses', $data);
        $post(['email' => 'a@example.test'])->assertStatus(422)->assertJsonValidationErrors('consent', 'response_schema.errors');
        $post(['email' => 'nope', 'consent' => true])->assertStatus(422);
        $post(['email' => ['a@example.test'], 'consent' => true])->assertStatus(422);
        $this->assertSame(0, EventFeedbackResponse::query()->count());

        $mine = $this->start();
        $this->phone($mine, '12')->assertStatus(422);
        $question = $this->form->questions()->first();
        $this->send($mine, 'PUT', '/answers/'.$question->id, ['value' => '4'])->assertStatus(422);
        $this->phone($mine);
        $this->send($mine, 'PATCH', '', ['name' => 'Asha']);
        foreach ([['value' => '9'], ['value' => ['4']], ['value' => ''], ['skip' => true], []] as $wrong) {
            $this->send($mine, 'PUT', '/answers/'.$question->id, $wrong)->assertStatus(422);
        }
        $this->assertSame(0, $this->response($mine)->answers->count());
    }

    public function test_nobody_reads_or_changes_someone_elses_feedback(): void
    {
        $mine = $this->start();
        $other = $this->start(['email' => 'mira@example.test']);
        $question = $this->form->questions()->first();
        foreach ([[$mine[0], ''], [$mine[0], 'wrong'], [$mine[0], $other[1]]] as $wrong) {
            $this->send($wrong, 'GET')->assertNotFound();
            $this->phone($wrong)->assertNotFound();
            $this->send($wrong, 'PUT', '/answers/'.$question->id, ['value' => '1'])->assertNotFound();
            $this->send($wrong, 'POST', '/submit')->assertNotFound();
        }
        // Only the token's hash is kept.
        $this->assertDatabaseMissing('event_feedback_response_metas', ['meta_value' => $mine[1]]);

        // A question of another form isn't this response's.
        $food = $this->event->feedbackForms()->create(['title' => 'Food', 'status' => EventFeedbackForm::OPEN, 'sort' => 20]);
        $theirs = $food->questions()->create(['event_id' => $this->event->id, 'title' => 'Taste', 'type' => EventFeedbackQuestion::TYPE_RATING, 'sort' => 10]);
        $this->phone($mine);
        $this->send($mine, 'PATCH', '', ['name' => 'Asha']);
        $this->send($mine, 'PUT', '/answers/'.$theirs->id, ['value' => '1'])->assertNotFound();

        // After a day the token no longer works.
        $this->travel(25)->hours();
        $this->send($mine, 'GET')->assertNotFound();
    }

    public function test_programs_are_refused_and_an_address_can_send_only_so_much(): void
    {
        $this->postJson(self::API.$this->form->uid.'/responses', ['email' => 'a@example.test', 'consent' => true, 'website' => 'http://x.test'])->assertStatus(422);
        $this->postJson(self::API.$this->form->uid.'/responses', ['email' => 'a@example.test', 'consent' => true, 'more' => str_repeat('x', 21 * 1024)])->assertStatus(422);
        $this->assertSame(0, EventFeedbackResponse::query()->count());

        // The two refused ones count as well.
        ConfProvider::from(Module::EVENT)->update(['feedback_starts_per_minute' => 4]);
        $this->start();
        $this->start();
        $this->postJson(self::API.$this->form->uid.'/responses', ['email' => 'a@example.test', 'consent' => true])->assertStatus(429);
    }

    public function test_trying_many_addresses_says_nothing_about_who_has_an_account(): void
    {
        $this->account('rahul@example.test', '+919800000001', 'Rahul Sen');
        ConfProvider::from(Module::EVENT)->update(['feedback_lookups_per_hour' => 1]);
        $this->phone($this->start(['email' => 'rahul@example.test']), '9800000001')->assertJsonPath(self::DATA.'.step', 'questions');
        // Looked up too often from one address: everyone is asked their name.
        $this->phone($this->start(['email' => 'rahul@example.test']), '9800000001')->assertJsonPath(self::DATA.'.step', 'name')->assertJsonPath(self::DATA.'.name', null);

        // Nor can one response try one address after another.
        $mine = $this->start();
        foreach (range(1, 5) as $n) {
            $this->send($mine, 'PATCH', '', ['email' => "try{$n}@example.test"])->assertOk();
        }
        $this->send($mine, 'PATCH', '', ['email' => 'try6@example.test'])->assertStatus(422);
    }

    public function test_a_form_that_is_not_open_says_why_and_takes_nothing(): void
    {
        $mine = $this->start();
        $this->form->update(['status' => EventFeedbackForm::CLOSED]);
        $this->getJson(self::API.$this->form->uid)->assertOk()->assertJsonPath(self::DATA.'.open', false)->assertJsonPath(self::DATA.'.reason_title', 'Feedback is closed')->assertJsonPath(self::DATA.'.reason', $this->club->name.' is not taking feedback for this event any more. Thank you for wanting to share yours.')->assertJsonMissingPath(self::DATA.'.questions');
        $this->postJson(self::API.$this->form->uid.'/responses', ['email' => 'a@example.test', 'consent' => true])->assertStatus(422);
        $this->phone($mine)->assertStatus(422);

        $this->form->update(['status' => EventFeedbackForm::OPEN]);
        $this->event->update(['starts_at' => now()->addDay()]);
        $this->getJson(self::API.$this->form->uid)->assertJsonPath(self::DATA.'.reason_title', 'Feedback is not open yet')->assertJsonPath(self::DATA.'.reason', 'You can give feedback once the event has started.');
        // An event that isn't published isn't there.
        $this->event->update(['status' => Event::STATUS_DRAFT]);
        $this->getJson(self::API.$this->form->uid)->assertNotFound();
        $this->getJson(self::API.$this->event->uid)->assertNotFound();
    }

    public function test_a_guest_of_a_registration_who_is_signed_in_counts_as_registered(): void
    {
        $pass = $this->registered($this->event, ['email' => 'asha@example.test']);
        $pass->persons()->create(['position' => 1, 'name' => 'Ravi', 'email' => 'Ravi@example.test']);
        $pass->persons()->create(['position' => 2, 'name' => 'Mira', 'phone' => '+91 98000 00012']);
        foreach (['ravi@example.test' => '+919800000011', 'mira@example.test' => '+919800000012', 'nobody@example.test' => '+919800000013'] as $email => $phone) {
            Sanctum::actingAs($this->account($email, $phone, 'Somebody'));
            $mine = $this->start();
            $this->answerAll($mine);
            $this->send($mine, 'POST', '/submit')->assertOk();
        }
        $feedback = app(EventFeedback::class);
        $this->assertSame(['average' => 4.0, 'responses' => 2], $feedback->summary($this->event));
        $this->assertSame([2, 3], [$feedback->results($this->form, true)['responses'], $feedback->results($this->form)['responses']]);
    }

    public function test_only_a_comment_of_someone_signed_in_and_registered_goes_on_without_approval(): void
    {
        $this->event->forceFill(['feature_screens' => true, 'screen_wall' => true, 'screen_approve' => false])->save();
        $mine = $this->start();
        $this->phone($mine);
        $this->send($mine, 'PATCH', '', ['name' => 'Asha']);
        $this->answerAll($mine, '<b>Great</b>');
        $this->send($mine, 'POST', '/submit', ['wall' => true])->assertOk();
        $this->assertSame(EventScreens::WAITING, $this->response($mine)->wall_status);

        // Signed in: any account may answer, only one registered for the event goes on at once.
        $rahul = $this->account('rahul@example.test', '+919800000001', 'Rahul Sen');
        Sanctum::actingAs($rahul);
        // And only their first one: nobody fills the wall.
        foreach (['' => EventScreens::WAITING, 'cancelled' => EventScreens::WAITING, 'registered' => EventScreens::SHOWN, 'again' => EventScreens::WAITING] as $registration => $expected) {
            if ($registration && $registration !== 'again') {
                $this->event->registrations()->updateOrCreate(['user_id' => $rahul->id], ['status' => $registration]);
            }
            $signedIn = $this->start();
            $this->answerAll($signedIn);
            $this->send($signedIn, 'POST', '/submit', ['wall' => true])->assertOk();
            $this->assertSame($expected, $this->response($signedIn)->wall_status, $registration);
        }
    }

    public function test_a_comment_is_on_the_screen_with_the_name_and_the_picture_only_when_asked_for(): void
    {
        $this->event->forceFill(['feature_screens' => true, 'screen_wall' => true, 'screen_approve' => false])->save();
        $this->getJson(self::API.$this->form->uid)
            ->assertJsonPath(self::DATA.'.last.1.label', 'With my name and profile image')
            ->assertJsonPath(self::DATA.'.last.1.showWhen', ['field' => 'wall', 'equals' => true]);

        $who = [];
        foreach ([['wall' => true], ['wall' => true, 'wall_name' => true], ['wall_name' => true]] as $i => $ticks) {
            $rahul = $this->account("rahul{$i}@example.test", '+91980000001'.$i, 'Rahul Sen');
            User::$pictures = [$rahul->id => 'https://pictures.test/rahul.jpg'];
            Sanctum::actingAs($rahul);
            $mine = $this->start();
            $this->answerAll($mine);
            $this->send($mine, 'POST', '/submit', $ticks)->assertOk();
            $response = $this->response($mine);
            $post = app(EventScreens::class)->post($response);
            $who[] = [$response->wall, $response->wall_name, $post['who'], $post['picture']];
            // The organiser sees who it is in any case.
            $this->assertSame('Rahul Sen', FeedbackPerson::at($this->event)->name($response));
        }
        User::$pictures = [];
        $this->assertSame([[true, false, 'Anonymous', null], [true, true, 'Rahul Sen', 'https://pictures.test/rahul.jpg'], [false, false, 'Anonymous', null]], $who);
    }

    public function test_the_organisers_list_of_responses_hides_who_is_anonymous_and_results_leave_guests_out_when_asked(): void
    {
        $this->actingAs($this->admin);
        $guest = EventFeedbackResponse::create(['event_id' => $this->event->id, 'event_feedback_form_id' => $this->form->id, 'email' => 'guest@example.test', 'phone' => '+91 98000 00005']);
        $guest->setMetas([EventFeedbackResponse::NAME => '=cmd()', EventFeedbackResponse::IP_ADDRESS => '203.0.113.7']);
        $hidden = EventFeedbackResponse::create(['event_id' => $this->event->id, 'event_feedback_form_id' => $this->form->id, 'email' => 'secret@example.test', 'anonymous' => true, 'completed_at' => now()]);
        $pass = $this->registered($this->event, ['email' => 'asha@example.test']);
        $known = EventFeedbackResponse::create(['event_id' => $this->event->id, 'event_feedback_form_id' => $this->form->id, 'user_id' => $pass->user_id, 'completed_at' => now()]);
        $known->answers()->create(['event_feedback_question_id' => $this->form->questions()->value('id'), 'rating' => 5]);
        $guest->answers()->create(['event_feedback_question_id' => $this->form->questions()->value('id'), 'rating' => 1]);

        $list = fn (string $search = '') => $this->getJson('/events/manage/feedback/responses/data?form='.$this->form->uid.'&search='.$search)->assertOk();
        $rows = collect($list()->json(self::DATA))->keyBy('uid');
        $this->assertSame(['=cmd()', 'Guest', 'Not finished', 'Not verified'], [$rows[$guest->uid]['name'], $rows[$guest->uid]['who_label'], $rows[$guest->uid]['status_label'], $rows[$guest->uid]['verified_label']]);
        $this->assertSame(['Registered', 'Signed in'], [$rows[$known->uid]['who_label'], $rows[$known->uid]['verified_label']]);
        $this->assertStringNotContainsString('secret', json_encode($rows[$hidden->uid]));
        $this->assertSame([], $list('secret')->json(self::DATA));
        $this->assertCount(1, $list('guest@')->json(self::DATA));
        // Opened: where it came from is not for organisers.
        $this->getJson('/events/manage/feedback/responses/data/'.$guest->uid)->assertOk()->assertJsonPath(self::DATA.'.ip_address', null);
        $this->assertStringNotContainsString('secret', $this->getJson('/events/manage/feedback/responses/data/'.$hidden->uid)->assertOk()->getContent());

        $feedback = app(EventFeedback::class);
        $this->assertSame([2, 1, 3.0], array_values(array_intersect_key($feedback->results($this->form), array_flip(['responses', 'unfinished', 'overall']))));
        $this->assertSame([1, 0, 5.0], array_values(array_intersect_key($feedback->results($this->form, true), array_flip(['responses', 'unfinished', 'overall']))));

        // The CSV: what people typed never runs as a formula, and no anonymous address.
        $csv = $this->get('/events/manage/feedback/'.$this->form->uid.'/results.csv')->streamedContent();
        $this->assertStringContainsString("'=cmd()", $csv);
        $this->assertStringNotContainsString('secret', $csv);

        // Found by the name the list shows; the name of an account nobody registered is never said.
        foreach (['rahul' => '+919800000031', 'mira' => '+919800000032'] as $name => $phone) {
            $account = $this->account("{$name}@example.test", $phone, ucfirst($name).' Sen');
            $typed[$name] = EventFeedbackResponse::create(['event_id' => $this->event->id, 'event_feedback_form_id' => $this->form->id, 'email' => "{$name}@example.test", 'phone' => '+91 98000 00039', 'matched_user_id' => $account->id]);
        }
        $this->registered($this->event, ['user_id' => $typed['rahul']->matched_user_id]);
        $this->assertSame([['Rahul Sen', 'Registered']], array_map(fn (array $row) => [$row['name'], $row['who_label']], $list('Sen')->json(self::DATA)));

        // Another organisation's admin sees none of it.
        $this->actingAs($this->memberOf($this->makeOrganisation('Beta Club'), 'admin'));
        $this->getJson('/events/manage/feedback/responses/data?form='.$this->form->uid)->assertNotFound();
        $this->getJson('/events/manage/feedback/responses/data/'.$guest->uid)->assertNotFound();
        $this->getJson('/events/manage/feedback/forms/data?event='.$this->event->uid)->assertNotFound();
        $this->deleteJson(self::FOUNDATION.'/entity/delete/event_feedback_responses/'.$guest->uid)->assertNotFound();
    }

    public function test_an_organiser_adds_a_form_closes_it_and_removes_a_made_up_feedback(): void
    {
        $this->actingAs($this->admin);
        $store = self::FOUNDATION.'/business-entity/store/event-feedback-form?event='.$this->event->uid;
        $this->postJson($store, ['title' => ''])->assertStatus(422);
        $this->postJson($store, ['title' => ' Food '])->assertCreated()->assertJsonPath('message', 'Food added.');
        $food = $this->event->feedbackForms()->where('title', 'Food')->sole();
        $this->assertSame([EventFeedbackForm::OPEN, 20, $this->admin->id, 6], [$food->status, (int) $food->sort, (int) $food->created_by, $food->questions()->count()]);

        $this->putJson(self::FOUNDATION.'/business-entity/update/event-feedback-form/'.$food->uid, ['title' => 'Food', 'status' => 'closed'])->assertOk();
        $this->assertFalse($food->fresh()->isOpen());
        $this->assertSame(6, $food->questions()->count(), 'the questions stay');
        $names = collect($this->getJson('/events/manage/feedback/forms/data?event='.$this->event->uid)->assertOk()->json(self::DATA));
        $this->assertSame([['Feedback', 'active'], ['Food', 'inactive']], $names->map(fn ($r) => [$r['title'], $r['status_tone']])->all());
        $this->deleteJson(self::FOUNDATION.'/business-entity/delete/event-feedback-form/'.$food->uid)->assertNotFound();

        // A response: read and removed only, also by its organiser.
        $fake = EventFeedbackResponse::create(['event_id' => $this->event->id, 'event_feedback_form_id' => $this->form->id, 'email' => 'fake@example.test']);
        $fake->setMeta(EventFeedbackResponse::NAME, 'Fake');
        $fake->answers()->create(['event_feedback_question_id' => $this->form->questions()->value('id'), 'rating' => 1]);
        $url = self::FOUNDATION.'/entity/';
        $this->putJson($url.'update/event_feedback_responses/'.$fake->uid, ['email' => 'x@example.test'])->assertNotFound();
        $this->postJson($url.'store/event_feedback_responses', ['event_id' => $this->event->id])->assertNotFound();
        $this->deleteJson($url.'delete/event_feedback_responses/'.$fake->uid)->assertOk();
        $this->assertDatabaseMissing('event_feedback_responses', ['id' => $fake->id]);
        $this->assertSame([0, 0], [DB::table('event_feedback_answers')->where('event_feedback_response_id', $fake->id)->count(), DB::table('event_feedback_response_metas')->where('ref_parent', $fake->id)->count()]);
        // The log: what happened, never whose it was.
        $log = Activity::query()->with('metas')->where('action', 'like', 'event.feedback%')->get();
        $this->assertEqualsCanonicalizing(['event.feedback_form_created', 'event.feedback_form_changed', 'event.feedback_response_removed'], $log->pluck('action')->all());
        $this->assertStringNotContainsString('fake@', $log->toJson());

        // A member is no organiser.
        $this->actingAs($this->memberOf($this->club))->postJson($store, ['title' => 'Mine'])->assertNotFound();
    }

    public function test_old_addresses_and_browsers_are_deleted_after_the_days_of_the_setting(): void
    {
        $mine = $this->start();
        $left = fn () => $this->response($mine)->metas->pluck('meta_key')->sort()->values()->all();
        $this->travel(2)->days();
        $this->artisan('event:prune-feedback-visitors')->assertSuccessful();
        $this->assertSame([EventFeedbackResponse::CONSENT_AT, EventFeedbackResponse::IP_ADDRESS, EventFeedbackResponse::USER_AGENT], $left());

        $this->travel(89)->days();
        ConfProvider::from(Module::EVENT)->update(['feedback_visitor_days' => 0]);
        $this->artisan('event:prune-feedback-visitors')->assertSuccessful();
        $this->assertCount(3, $left(), '0: kept');
        ConfProvider::from(Module::EVENT)->update(['feedback_visitor_days' => 90]);
        $this->artisan('event:prune-feedback-visitors')->assertSuccessful();
        $this->assertSame([EventFeedbackResponse::CONSENT_AT], $left());
    }

    public function test_an_event_has_its_lists_in_the_menu(): void
    {
        $this->assertStringContainsString('?event='.$this->event->uid, (string) EventTables::feedbackFormsUrl($this->event));
        $this->assertStringContainsString('?form='.$this->form->uid, (string) EventTables::feedbackResponsesUrl($this->form));
    }
}
