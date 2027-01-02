<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Screens: a screen for the hall with slides, the rating, a QR code and the live feedback wall. */
class EventScreenTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function startedEvent(array $features = ['screens']): Event
    {
        $event = $this->makeEvent($this->club, ['type' => 'Reunion', 'starts_at' => now()->subHour(), 'feedback_enabled' => true, 'feedback_anonymous' => true, 'features' => $features]);
        FeedbackPresets::apply($event);

        return $event;
    }

    private function attendee(Event $event)
    {
        $user = $this->memberOf($this->club);
        $event->registrations()->create(['user_id' => $user->id, 'status' => 'registered']);

        return $user;
    }

    private function answers(Event $event, string $comment, array $extra = []): array
    {
        return $event->feedbackQuestions()->get()->mapWithKeys(fn (EventFeedbackQuestion $q) => ['q'.$q->id => match ($q->type) {
            EventFeedbackQuestion::TYPE_RATING => 5,
            EventFeedbackQuestion::TYPE_YES_NO => '1',
            default => $comment,
        }])->all() + $extra;
    }

    private function screen(string $url): array
    {
        return $this->getJson(parse_url($url, PHP_URL_PATH).'/data')->assertOk()->json('data');
    }

    public function test_the_wall_shows_comments_people_agreed_to_after_approval(): void
    {
        $event = $this->startedEvent();
        $this->actingAs($this->admin)->get('/events/manage/'.$event->uid.'/screen')->assertOk()->assertSee('Open screen');
        $url = app(EventScreens::class)->url($event->fresh());

        // Settings: a slide, approve first.
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid.'/screen', [
            'message' => 'Welcome to the Reunion!', 'wall' => true, 'approve' => true, 'rating' => true, 'qr' => true, 'seconds' => 8, 'theme' => 'dark',
            'slides' => [['title' => 'Lunch at 1 pm', 'text' => 'In the garden']],
        ])->assertOk();

        // The feedback form asks; only with the person's yes does a comment go to the wall.
        $this->assertContains('wall', array_column(EventForms::feedback($event->fresh())['fields'], 'id'));
        $rahul = $this->attendee($event);
        $this->actingAs($rahul)->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Wonderful evening', ['wall' => true, 'wall_name' => true]))->assertOk();
        $quiet = $this->attendee($event);
        $this->actingAs($quiet)->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Keep this to the organisers'))->assertOk();
        $anon = $this->attendee($event);
        $this->actingAs($anon)->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Great food', ['wall' => true, 'anonymous' => true]))->assertOk();

        // Nothing on the screen until approved; the screen needs no sign-in.
        auth()->logout();
        $data = $this->screen($url);
        $this->assertSame(['Welcome to the Reunion!', 8, [], 5.0], [$data['message'], $data['seconds'], $data['wall'], (float) $data['rating']['average']]);
        $this->assertSame('Lunch at 1 pm', $data['slides'][0]['title']);
        $this->assertNotNull($data['feedback_url']);

        // The organisers' table: the two who agreed, waiting.
        $wall = $this->actingAs($this->admin)->getJson('/events/manage/'.$event->uid.'/screen/wall')->assertOk();
        $rows = $wall->json('response_schema.data') ?? $wall->json('data');
        $this->assertCount(2, $rows);
        $this->assertSame(['Waiting for approval', 'Waiting for approval'], array_column($rows, 'wall_label'));
        // The list's own buttons: Show and Hide for one that waits, and the answer is the row as it is now.
        $buttons = array_column(EventTables::wall()['row_actions'], null, 'label');
        $this->assertSame([['waiting', 'hidden'], ['waiting', 'shown']], [$buttons['Show']['when']['wall_status'], $buttons['Hide']['when']['wall_status']]);
        foreach ($rows as $row) {
            $this->actingAs($this->admin)->json($buttons['Show']['method'], str_replace('{uid}', $row['uid'], $buttons['Show']['url']), $buttons['Show']['data'])->assertOk()
                ->assertJsonPath('data.uid', $row['uid'])->assertJsonPath('data.wall_label', 'On the screen');
        }
        $this->assertSame(['Great food', 'Wonderful evening'], array_column($this->screen($url)['wall'], 'text'));
        $this->assertSame(['Anonymous', $rahul->name], array_column($this->screen($url)['wall'], 'who'));

        // Hidden: off the screen.
        $this->actingAs($this->admin)->putJson('/events/manage/screen/posts/'.$rows[0]['uid'], ['wall_status' => 'hidden'])->assertOk();
        $this->assertCount(1, $this->screen($url)['wall']);

        // A new address: the old one stops working.
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid.'/screen', ['wall' => true, 'new_key' => true])->assertOk();
        $this->getJson(parse_url($url, PHP_URL_PATH).'/data')->assertNotFound();
        $this->get(parse_url(app(EventScreens::class)->url($event->fresh()), PHP_URL_PATH))->assertOk()->assertSee('Scan to give feedback');
    }

    public function test_the_screen_has_the_rating_of_each_question_of_people_registered(): void
    {
        $event = $this->startedEvent();
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid.'/screen', ['wall' => true, 'rating' => true])->assertOk();
        $url = app(EventScreens::class)->url($event->fresh());
        $this->assertSame([null, []], [$this->screen($url)['rating'], $this->screen($url)['questions']]);

        $ratings = $event->feedbackQuestions()->where('type', EventFeedbackQuestion::TYPE_RATING)->orderBy('id')->get();
        $first = $ratings->first();
        $this->actingAs($this->attendee($event))->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Lovely'))->assertOk();
        $this->actingAs($this->attendee($event))->postJson('/events/'.$event->uid.'/feedback', ['q'.$first->id => 2] + $this->answers($event, 'Too loud'))->assertOk();
        // Someone who isn't registered (any more) doesn't count, as in the rating at the top.
        $left = $this->attendee($event);
        $this->actingAs($left)->postJson('/events/'.$event->uid.'/feedback', ['q'.$first->id => 1] + $this->answers($event, 'Bad'))->assertOk();
        $event->registrations()->where('user_id', $left->id)->update(['status' => 'cancelled']);

        $data = $this->screen($url);
        // Only questions with a rating: no yes or no, no comments.
        $this->assertSame($ratings->pluck('title')->all(), array_column($data['questions'], 'title'));
        $this->assertSame([3.5, 2], [(float) $data['questions'][0]['average'], $data['questions'][0]['responses']]);
        $this->assertSame(2, $data['rating']['responses']);

        // The rating switched off: none of them.
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid.'/screen', ['wall' => true, 'rating' => false])->assertOk();
        $this->assertSame([null, []], [$this->screen($url)['rating'], $this->screen($url)['questions']]);
    }

    public function test_without_approval_comments_go_straight_on_and_without_the_pack_there_is_no_screen(): void
    {
        $event = $this->startedEvent();
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid.'/screen', ['wall' => true, 'approve' => false])->assertOk();
        $rahul = $this->attendee($event);
        $this->actingAs($rahul)->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Superb', ['wall' => true]))->assertOk();
        $this->assertSame(EventScreens::SHOWN, EventFeedbackResponse::query()->sole()->wall_status);
        $this->assertSame('Superb', $this->screen(app(EventScreens::class)->url($event->fresh()))['wall'][0]['text']);

        // Their next one waits: nobody fills the wall.
        $this->postJson('/events/'.$event->uid.'/feedback', $this->answers($event, 'Superb again', ['wall' => true]))->assertOk();
        $again = EventFeedbackResponse::query()->latest('id')->first();
        $this->assertSame(EventScreens::WAITING, $again->wall_status);
        $again->delete();

        // Another organisation's admin can't approve.
        $stranger = $this->memberOf($this->makeOrganisation('Beta Club'), 'admin');
        $this->actingAs($stranger)->putJson('/events/manage/screen/posts/'.EventFeedbackResponse::query()->sole()->uid, ['wall_status' => 'hidden'])->assertNotFound();

        // No Screens pack: no screen page, no wall question.
        $plain = $this->startedEvent([]);
        $this->actingAs($this->admin)->get('/events/manage/'.$plain->uid.'/screen')->assertNotFound();
        $this->assertNotContains('wall', array_column(EventForms::feedback($plain)['fields'], 'id'));
    }
}
