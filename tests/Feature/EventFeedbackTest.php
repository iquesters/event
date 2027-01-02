<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventRegistrar;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\FeedbackCard;
use Iquesters\Event\Support\FeedbackPerson;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;

class EventFeedbackTest extends TestCase
{
    /** A reunion that started an hour ago, with feedback on and its preset questions. */
    private function startedEvent(Organisation $organisation, array $attributes = []): Event
    {
        $event = $this->makeEvent($organisation, $attributes + [
            'type' => 'Reunion',
            'starts_at' => now()->subHour(),
            'feedback_enabled' => true,
            'feedback_anonymous' => true,
        ]);
        FeedbackPresets::apply($event);

        return $event;
    }

    /** The feedback form's fields (q{question id}) for the preset: ratings, yes / no, text. */
    private function formAnswers(Event $event, int $rating = 4): array
    {
        return collect($this->answers($event, $rating))->mapWithKeys(fn ($v, $id) => ['q'.$id => $v])->all();
    }

    /** Answers to the preset: ratings, yes / no, text. */
    private function answers(Event $event, int $rating = 4): array
    {
        return $event->feedbackQuestions()->get()->mapWithKeys(fn (EventFeedbackQuestion $q) => [$q->id => match ($q->type) {
            EventFeedbackQuestion::TYPE_RATING => $rating,
            EventFeedbackQuestion::TYPE_YES_NO => '1',
            default => 'Loved it',
        }])->all();
    }

    private function attendee(Organisation $organisation, Event $event)
    {
        $user = $this->memberOf($organisation);
        // Registered before the event started.
        $event->registrations()->create(['user_id' => $user->id, 'status' => 'registered']);

        return $user;
    }

    public function test_the_preset_follows_the_event_type(): void
    {
        $event = $this->startedEvent($this->makeOrganisation());

        $titles = $event->feedbackQuestions()->pluck('title')->all();
        $this->assertContains('Chances to meet old friends', $titles);
        $this->assertSame(['rating', 'rating', 'rating', 'rating', 'yes_no', 'text'], $event->feedbackQuestions()->pluck('type')->all());

        // Applying again keeps edited questions.
        $event->feedbackQuestions()->first()->update(['title' => 'Changed']);
        FeedbackPresets::apply($event);
        $this->assertSame('Changed', $event->feedbackQuestions()->first()->title);
    }

    public function test_attendees_give_feedback_on_one_page_also_again(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $user = $this->attendee($organisation, $event);
        $this->actingAs($user);

        $this->get("/events/{$event->uid}")->assertSee('Give feedback');
        // The page holds the event's feedback form (form schema built from its questions).
        $this->get("/events/{$event->uid}/feedback")->assertOk()->assertSee('id="event-feedback-'.strtolower($event->uid).'"', false);
        $schema = $this->openedForm('event-feedback-'.strtolower($event->uid));
        $this->assertSame('How was the event overall?', $schema['fields'][0]['label']);

        $this->postJson("/events/{$event->uid}/feedback", $this->formAnswers($event) + ['anonymous' => '1'])
            ->assertOk()->assertJsonPath('redirect_url', route('events.show', $event->uid));

        $response = EventFeedbackResponse::firstOrFail();
        $this->assertTrue($response->anonymous);
        $this->assertSame(6, $response->answers()->count());

        $this->assertSame([$event->feedbackForms()->sole()->id, true], [$response->event_feedback_form_id, $response->isFinished()]);

        // The same person may send several.
        $this->postJson("/events/{$event->uid}/feedback", $this->formAnswers($event))->assertOk();
        $this->assertSame(2, $event->feedbackResponses()->finished()->count());
    }

    public function test_required_answers_and_ratings_are_checked(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $this->actingAs($this->attendee($organisation, $event));
        $first = $event->feedbackQuestions()->first();

        // Errors come back under the form's fields (q{id}).
        $this->postJson("/events/{$event->uid}/feedback", ['q'.$first->id => 9])
            ->assertStatus(422)->assertJsonValidationErrors('q'.$first->id);
        $this->assertSame(0, EventFeedbackResponse::count());
    }

    public function test_only_attendees_after_the_start_may_answer(): void
    {
        $organisation = $this->makeOrganisation();
        $feedback = app(EventFeedback::class);

        $started = $this->startedEvent($organisation);
        $this->assertSame('Only people registered for this event can give feedback.', $feedback->closedReason($this->memberOf($organisation), $started));

        $later = $this->startedEvent($organisation, ['title' => 'Later', 'starts_at' => now()->addDay()]);
        $user = $this->memberOf($organisation);
        app(EventRegistrar::class)->register($user, $later);
        $this->assertSame('You can give feedback once the event has started.', $feedback->closedReason($user, $later));

        $off = $this->startedEvent($organisation, ['title' => 'Off', 'feedback_enabled' => false]);
        $this->assertSame('Feedback is not open for this event.', $feedback->closedReason($this->attendee($organisation, $off), $off));
    }

    public function test_results_poster_and_csv_for_admins(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $feedback = app(EventFeedback::class);
        $feedback->submit($this->attendee($organisation, $event), $event, $this->answers($event, 5));
        $ann = $this->attendee($organisation, $event);
        $feedback->submit($ann, $event, $this->answers($event, 3));

        $form = $event->feedbackForms()->sole();
        $results = $feedback->results($form);
        $this->assertSame([2, 0], [$results['responses'], $results['unfinished']]);
        $this->assertSame(4.0, $results['overall']);
        $this->assertSame([5 => 1, 4 => 0, 3 => 1, 2 => 0, 1 => 0], $results['questions'][0]['spread']);
        $this->assertSame(2, $results['questions'][4]['yes']);

        $this->actingAs($this->memberOf($organisation, 'admin'));
        $page = "/events/manage/feedback/{$form->uid}";
        $this->get("{$page}/results")->assertOk()->assertSee('Loved it')->assertSee($ann->name);
        $this->get("{$page}/poster")->assertOk()->assertSee(route('events.feedback.form', $form->uid), false);
        $this->assertStringContainsString('Loved it', $this->get("{$page}/results.csv")->streamedContent());
        // The addresses it had while an event had one form lead to the event's forms.
        foreach (['', '/questions', '/poster'] as $old) {
            $this->get("/events/manage/{$event->uid}/feedback{$old}")->assertRedirect(EventTables::feedbackFormsUrl($event));
        }

        // Members can't see the results.
        $this->actingAs($ann)->get("{$page}/results")->assertForbidden();
        // Another organisation's admin neither.
        $this->actingAs($this->memberOf($this->makeOrganisation('Beta Club'), 'admin'));
        foreach (['questions', 'results', 'results.csv', 'poster'] as $name) {
            $this->get("{$page}/{$name}")->assertNotFound();
        }
    }

    public function test_admins_edit_the_questions(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $first = $event->feedbackQuestions()->first();
        $this->actingAs($this->memberOf($organisation, 'admin'));

        // The questions form (repeater) posts its rows; rows keep their id.
        $form = $event->feedbackForms()->sole();
        $this->putJson("/events/manage/feedback/{$form->uid}/questions", ['questions' => [
            ['id' => $first->id, 'title' => 'Overall?', 'type' => 'rating', 'required' => true],
            ['title' => 'Bring a friend next time?', 'type' => 'yes_no'],
        ]])->assertOk();

        $this->assertSame(['Overall?', 'Bring a friend next time?'], $event->feedbackQuestions()->pluck('title')->all());
        $this->assertSame($first->id, $event->feedbackQuestions()->first()->id);

        $this->putJson("/events/manage/feedback/{$form->uid}/preset")->assertOk();
        $this->assertSame(6, $event->feedbackQuestions()->count());
    }

    public function test_a_form_has_at_most_as_many_questions_as_the_super_admin_sets(): void
    {
        $organisation = $this->makeOrganisation();
        $form = $this->startedEvent($organisation)->feedbackForms()->sole();
        $page = "/events/manage/feedback/{$form->uid}/questions";
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $rows = fn (int $n) => ['questions' => array_map(fn ($i) => ['title' => "Question {$i}", 'type' => 'yes_no'], range(1, $n))];

        $this->get($page)->assertOk()->assertSee('about 7 questions')->assertSee('at most 30');
        $this->putJson($page, $rows(31))->assertJsonValidationErrors(['questions' => 'at most 30 questions']);
        $this->putJson($page, $rows(9))->assertOk();

        ConfProvider::from(Module::EVENT)->update(['feedback_max_questions' => 8]);
        // The form keeps its nine and can be changed, but it gets no tenth.
        $this->putJson($page, $rows(9))->assertOk();
        $this->putJson($page, $rows(10))->assertJsonValidationErrors(['questions' => 'at most 9 questions']);
        $this->putJson($page, $rows(8))->assertOk();
        $this->putJson($page, $rows(9))->assertJsonValidationErrors(['questions' => 'at most 8 questions']);
    }

    public function test_the_organiser_chooses_how_a_rating_looks(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $form = $event->feedbackForms()->sole();
        $page = "/events/manage/feedback/{$form->uid}";
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $this->assertSame(['stars', null], [$event->feedbackQuestions()->first()->rating_style, $event->feedbackQuestions()->get()->last()->rating_style]);

        $this->putJson("{$page}/questions", ['questions' => [
            ['title' => 'Overall', 'type' => 'rating.emoji', 'required' => true],
            ['title' => 'Food', 'type' => 'rating.words', 'required' => true],
            ['title' => 'Venue', 'type' => 'rating.numbers', 'required' => true],
            // A page opened before the looks came.
            ['title' => 'Music', 'type' => 'rating', 'required' => true],
            ['title' => 'Again?', 'type' => 'yes_no'],
        ]])->assertOk();
        $this->assertSame(['emoji', 'words', 'numbers', 'stars', null], $form->questions()->pluck('rating_style')->all());
        $this->assertSame(['rating', 'rating', 'rating', 'rating', 'yes_no'], $form->questions()->pluck('type')->all());
        $this->putJson("{$page}/questions", ['questions' => [['title' => 'Overall', 'type' => 'rating.hearts']]])->assertUnprocessable();
        $this->get("{$page}/questions")->assertOk()->assertSee('rating.emoji', false);

        // People see the labels of the look, best first; the value stays 5 to 1.
        $options = fn (string $title) => array_column(EventForms::feedbackQuestion($form->questions()->firstWhere('title', $title))['options'], 'label', 'value');
        $this->assertSame([5 => '😍', 4 => '🙂', 3 => '😐', 2 => '🙁', 1 => '😡'], $options('Overall'));
        $this->assertSame([5 => 'Excellent', 4 => 'Very good', 3 => 'Good', 2 => 'Fair', 1 => 'Poor'], $options('Food'));
        $this->assertSame([5 => '5', 4 => '4', 3 => '3', 2 => '2', 1 => '1'], $options('Venue'));
        $this->getJson('/api/event/v1/public/feedback/'.$form->uid)->assertOk()
            ->assertJsonPath('response_schema.data.questions.0.rating_style', 'emoji')
            ->assertJsonPath('response_schema.data.questions.4.rating_style', null);

        $answers = $form->questions()->get()->mapWithKeys(fn ($q) => [$q->id => $q->type === 'rating' ? 4 : true])->all();
        $response = app(EventFeedback::class)->submit($this->attendee($organisation, $event), $event, $answers);
        $this->assertSame(4.0, app(EventFeedback::class)->results($form)['overall']);
        $this->get("{$page}/results")->assertOk()->assertSee('😍')->assertSee('Excellent');
        $this->assertSame(['🙂', 'Very good', '4', '★★★★☆', 'Yes'], array_column(FeedbackCard::openedResponse($response->fresh(), FeedbackPerson::at($event), false)['answers_list'], 'answer'));
    }

    public function test_a_question_has_a_description_under_it(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $form = $event->feedbackForms()->sole();
        $page = "/events/manage/feedback/{$form->uid}/questions";
        $this->actingAs($this->memberOf($organisation, 'admin'));

        $this->putJson($page, ['questions' => [
            ['title' => 'Food', 'description' => '  Taste, choice and waiting time. ', 'type' => 'rating.stars', 'required' => true],
            ['title' => 'Again?', 'description' => '  ', 'type' => 'yes_no'],
        ]])->assertOk();
        $this->assertSame(['Taste, choice and waiting time.', null], $form->questions()->pluck('description')->all());
        $this->putJson($page, ['questions' => [['title' => 'Food', 'description' => str_repeat('x', 256), 'type' => 'rating.stars']]])->assertUnprocessable();
        $this->get($page)->assertOk()->assertSee('Taste, choice and waiting time.');

        $questions = $this->getJson('/api/event/v1/public/feedback/'.$form->uid)->assertOk()->json('response_schema.data.questions');
        $this->assertSame(['Taste, choice and waiting time.', null], [$questions[0]['field']['helperText'] ?? null, $questions[1]['field']['helperText'] ?? null]);
        // Taken out again.
        $this->putJson($page, ['questions' => [['id' => $questions[0]['id'], 'title' => 'Food', 'type' => 'rating.stars', 'required' => true]]])->assertOk();
        $this->assertNull($form->questions()->sole()->description);
    }

    public function test_each_forms_address_opens_that_form(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation);
        $food = $event->feedbackForms()->create(['title' => 'Food', 'status' => EventFeedbackForm::OPEN, 'sort' => 20]);
        $taste = $food->questions()->create(['event_id' => $event->id, 'title' => 'Taste', 'type' => EventFeedbackQuestion::TYPE_RATING, 'sort' => 10]);
        $this->actingAs($this->attendee($organisation, $event));
        $page = "/events/{$food->uid}/feedback";

        $this->get("/feedback/{$food->uid}")->assertRedirect(route('events.feedback.show', $food->uid));
        $this->get($page)->assertOk()->assertSee('id="event-feedback-'.strtolower($food->uid).'"', false);
        $this->assertSame(['Taste'], array_column($this->openedForm(EventForms::feedbackSlug($food))['fields'], 'label'));
        $this->postJson($page, ['q'.$taste->id => '4'])->assertOk();
        $this->assertSame($food->id, EventFeedbackResponse::query()->sole()->event_feedback_form_id);

        // Closed: it says so and takes nothing, although the event's other form is open.
        $food->update(['status' => EventFeedbackForm::CLOSED]);
        $this->get($page)->assertOk()->assertSee('is not taking feedback for this event any more')->assertDontSee('id="event-feedback-', false);
        $this->postJson($page, ['q'.$taste->id => '4'])->assertUnprocessable();
        $this->assertSame(1, EventFeedbackResponse::query()->count());

        // Not for someone who can't see the event.
        $event->forceFill(['status' => Event::STATUS_DRAFT])->save();
        $this->get($page)->assertNotFound();
    }

    public function test_the_event_page_shows_the_rating_once_it_is_over(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->startedEvent($organisation, ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()]);
        $user = $this->attendee($organisation, $event);
        app(EventFeedback::class)->submit($user, $event, $this->answers($event, 4));

        $this->actingAs($user)->get("/events/{$event->uid}")->assertOk()->assertSee('4')->assertSee('from 1 response');

        // Anyone may answer, under any email: only people registered count here, Results has everyone.
        $form = $event->feedbackForms()->sole();
        $question = $form->questions()->value('id');
        foreach ([['email' => 'made.up@example.test'], ['user_id' => $this->makeUser()->id], ['email' => 'asha@example.test']] as $who) {
            EventFeedbackResponse::create($who + ['event_id' => $event->id, 'event_feedback_form_id' => $form->id, 'completed_at' => now()])
                ->answers()->create(['event_feedback_question_id' => $question, 'rating' => 1]);
        }
        $feedback = app(EventFeedback::class);
        $this->assertSame(['average' => 4.0, 'responses' => 1], $feedback->summary($event));
        $this->assertSame(4, $feedback->results($form)['responses']);
        // Typed by someone registered, without signing in.
        $asha = $this->makeUser();
        $event->registrations()->create(['user_id' => $asha->id, 'email' => 'Asha@example.test', 'phone' => '+91 98000 00001', 'status' => 'registered']);
        $first = fn () => array_intersect_key(collect($feedback->forScreen($event)['questions'])->firstWhere('id', $question), ['average' => 0, 'responses' => 0]);
        $this->assertSame(['average' => 2.5, 'responses' => 2], $first());
        $this->assertSame(2, $feedback->summary($event)['responses']);

        // Again and again, by email, by mobile however it is written, or signed in: one person, one counts. Their
        // newest one signed in, also when somebody types their email afterwards, or their mobile while signed in themselves.
        $stranger = ['user_id' => $this->makeUser()->id, 'phone' => '+919800000001'];
        foreach ([[$stranger, 1], [['email' => 'asha@example.test'], 1], [['email' => 'other@example.test', 'phone' => '+919800000001'], 2], [['user_id' => $asha->id], 5], [['email' => 'asha@example.test'], 1], [$stranger, 1]] as $i => [$who, $rating]) {
            EventFeedbackResponse::create($who + ['event_id' => $event->id, 'event_feedback_form_id' => $form->id, 'completed_at' => now()->addMinutes($i + 1)])
                ->answers()->create(['event_feedback_question_id' => $question, 'rating' => $rating]);
        }
        $this->assertSame(['average' => 4.5, 'responses' => 2], $first());
        $this->assertSame(2, $feedback->summary($event)['responses']);
        $this->assertSame(10, $feedback->results($form)['responses']);
        // Another form of the event counts by itself.
        $food = $event->feedbackForms()->create(['title' => 'Food', 'status' => EventFeedbackForm::OPEN]);
        $lunch = EventFeedbackResponse::create(['user_id' => $asha->id, 'event_id' => $event->id, 'event_feedback_form_id' => $food->id, 'completed_at' => now()->addHour()]);
        $this->assertSame(2, $feedback->summary($event)['responses'], 'no rating in it');
        $lunch->answers()->create(['event_feedback_question_id' => $question, 'rating' => 3]);
        $this->assertSame(['average' => 4.0, 'responses' => 3], $feedback->summary($event));
    }
}
