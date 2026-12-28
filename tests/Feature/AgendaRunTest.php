<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaChange;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Services\AgendaBoard;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Tests\Fakes\FakeNotifications;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Jobs\RecordHistoryJob;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Organisation\Models\Organisation;

/** Running an agenda on the day: each button, its history, Undo, and what people see meanwhile. */
class AgendaRunTest extends TestCase
{
    private Organisation $club;

    private $admin;

    private Event $event;

    private EventRoom $hall;

    /** @var array<string, EventAgendaSession> */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EventSeeder::class);
        Carbon::setTestNow('2027-01-03 11:10:00');
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
        $this->event = $this->makeEvent($this->club, ['title' => 'Annual Meet', 'visibility' => 'public', 'features' => ['schedule'],
            'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-04 18:00:00']);
        app(EventSchedule::class)->syncDays($this->event);
        $this->hall = $this->event->rooms()->create(['name' => 'Main hall', 'sort' => 1]);

        $this->add('Talk', '11:00', '11:30');
        $this->add('Tea', '11:30', '11:50');
        $this->add('Panel', '11:50', '12:30');
        $this->add('Lunch', '12:30', '13:30', ['is_fixed' => true]);
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** As one made before there were statuses, unless given. */
    private function add(string $title, string $from, ?string $to, array $values = []): EventAgendaSession
    {
        return $this->sessions[$title] = EventAgendaSession::create($values + [
            'event_id' => $this->event->id, 'day_id' => $this->event->days()->first()->id, 'room_id' => $this->hall->id, 'title' => $title,
            'starts_at' => "2027-01-03 {$from}:00", 'ends_at' => $to ? "2027-01-03 {$to}:00" : null, 'speakers' => 'Asha Roy',
        ]);
    }

    private function board(): array
    {
        return app(AgendaBoard::class)->run($this->event->fresh());
    }

    private function room(string $name = 'Main hall'): array
    {
        return collect($this->board()['rooms'])->firstWhere('name', $name);
    }

    private function press(string $action, string $title, array $more = []): TestResponse
    {
        $session = $this->sessions[$title]->fresh();
        $room = collect($this->board()['rooms'])->first(fn (array $room) => in_array($session->uid, array_column($room['sessions'], 'uid'), true));

        return $this->send($more + ['action' => $action, 'session' => $session->uid, 'token' => $room['token'] ?? null]);
    }

    private function send(array $input): TestResponse
    {
        return $this->putJson("/api/foundation/v1/business-entity/update/event-agenda/{$this->event->uid}", $input);
    }

    /** @return array<string, string> title => "status 11:00-11:30" */
    private function agenda(): array
    {
        return $this->event->agendaSessions()->get()->mapWithKeys(fn (EventAgendaSession $s) => [
            $s->title => $s->pressed().' '.$s->starts_at->format('H:i').'-'.$s->ends_at?->format('H:i'),
        ])->all();
    }

    private function metas(string $title): array
    {
        $metas = array_filter($this->sessions[$title]->fresh()->metaValues());
        krsort($metas);

        return $metas;
    }

    private function refusal(TestResponse $response, string $code): array
    {
        return $response->assertStatus(409)->assertJsonPath('response_schema.errors.code', $code)->json('response_schema.errors');
    }

    public function test_start_end_and_start_next(): void
    {
        $answer = $this->press('start', 'Talk')->assertOk()->json('response_schema.data');
        $this->assertSame(['live 11:00-11:30', 'planned 11:30-11:50'], array_values(array_slice($this->agenda(), 0, 2)));
        $this->assertSame(['started_at' => '2027-01-03 11:10:00'], $this->metas('Talk'));
        $talk = $answer['rooms'][0]['sessions'][0];
        $this->assertSame(['now', ['end', 'start_next', 'time', 'cancel'], null, null], [$talk['state'], $talk['buttons'], $talk['over_by'], $talk['planned_ends_at']]);
        $this->assertSame('Talk: Started', $answer['rooms'][0]['undo']['label']);

        // Over its time: it stays on until someone ends it, and the next one is Soon.
        Carbon::setTestNow('2027-01-03 11:34:20');
        [$talk, $tea] = $this->room()['sessions'];
        $this->assertSame(['now', 4, 'soon', null], [$talk['state'], $talk['over_by'], $tea['state'], $tea['over_by']]);

        $this->press('start_next', 'Talk')->assertOk();
        $this->assertSame(['Talk' => 'ended 11:00-11:30', 'Tea' => 'live 11:30-11:50', 'Panel' => 'planned 11:50-12:30', 'Lunch' => 'planned 12:30-13:30'], $this->agenda());
        $this->assertSame(['started_at' => '2027-01-03 11:10:00', 'ended_at' => '2027-01-03 11:34:20'], $this->metas('Talk'));
        $this->assertSame(['started_at' => '2027-01-03 11:34:20'], $this->metas('Tea'));

        // Starting another one ends the one that is on.
        $this->press('start', 'Lunch')->assertOk();
        $this->assertSame(['ended', 'planned', 'live'], [$this->sessions['Tea']->fresh()->status, $this->sessions['Panel']->fresh()->pressed(), $this->sessions['Lunch']->fresh()->status]);
        $this->assertSame([['reschedule'], []], [array_slice($this->room()['sessions'][2]['buttons'], 2, 1), $this->room()['sessions'][0]['buttons']]);

        // What was pressed is a number in the database, a word everywhere else.
        $this->assertSame(MasterList::id('event_agenda_session_status', 'live'), (int) DB::table('event_agenda_sessions')->where('title', 'Lunch')->value('status'));
    }

    public function test_more_time_asks_then_moves_or_keeps(): void
    {
        $this->press('start', 'Talk')->assertOk();
        $asked = $this->refusal($this->press('time', 'Talk', ['minutes' => 10])->assertJsonPath('message', 'Move the later sessions, or keep their times?'), 'choose');
        $this->assertSame([
            ['title' => 'Tea', 'from' => '11:30 AM – 11:50 AM', 'to' => '11:40 AM – 12:00 PM'],
            ['title' => 'Panel', 'from' => '11:50 AM – 12:30 PM', 'to' => '12:00 PM – 12:40 PM'],
        ], $asked['move']['sessions']);
        $this->assertSame([['Panel runs 10 min into Lunch.'], [['title' => 'Tea', 'from' => '11:30 AM – 11:50 AM', 'to' => '11:40 AM – 11:50 AM']], null],
            [$asked['move']['warnings'], $asked['keep']['sessions'], $asked['keep']['refused']]);
        $this->assertSame('planned 11:30-11:50', $this->agenda()['Tea']);

        $answer = $this->press('time', 'Talk', ['minutes' => 10, 'later' => 'move'])->assertOk()->json('response_schema.data');
        $this->assertSame(['Talk' => 'live 11:00-11:40', 'Tea' => 'planned 11:40-12:00', 'Panel' => 'planned 12:00-12:40', 'Lunch' => 'planned 12:30-13:30'], $this->agenda());
        $this->assertSame(['Panel runs 10 min into Lunch.'], $answer['warnings']);
        $this->assertSame(['Talk +10 min', '2027-01-03T11:30:00Z', null], [$answer['rooms'][0]['undo']['label'], $answer['rooms'][0]['sessions'][0]['planned_ends_at'], $answer['rooms'][0]['sessions'][0]['planned_starts_at']]);
        $this->assertSame(['planned_starts_at' => '2027-01-03 11:30:00', 'planned_ends_at' => '2027-01-03 11:50:00'], $this->metas('Tea'));
        $this->assertSame([], $this->metas('Lunch'));

        // A later press leaves the plan alone.
        $this->press('time', 'Talk', ['minutes' => 5, 'later' => 'keep'])->assertOk();
        $this->assertSame(['live 11:00-11:45', 'planned 11:45-12:00', 'planned 12:00-12:40'], array_values(array_slice($this->agenda(), 0, 3)));
        $this->assertSame('2027-01-03 11:30:00', $this->metas('Tea')['planned_starts_at']);
        // No time left for tea.
        $this->press('time', 'Talk', ['minutes' => 15, 'later' => 'keep'])->assertStatus(422)->assertJsonPath('response_schema.errors.minutes.0', 'Tea would have no time left.');

        // Less time: the organiser is asked too.
        $asked = $this->refusal($this->press('time', 'Talk', ['minutes' => -5])->assertJsonPath('message', 'Bring the later sessions forward by 5 min?'), 'choose');
        $this->assertSame([['title' => 'Tea', 'from' => '11:45 AM – 12:00 PM', 'to' => '11:40 AM – 11:55 AM'], []], [$asked['move']['sessions'][0], $asked['keep']['sessions']]);
        $this->assertSame('live 11:00-11:45', $this->agenda()['Talk']);
        $this->press('time', 'Talk', ['minutes' => -5, 'later' => 'keep'])->assertOk();
        $this->assertSame(['live 11:00-11:40', 'planned 11:45-12:00'], array_values(array_slice($this->agenda(), 0, 2)));
        $this->assertSame('Talk −5 min', $this->room()['undo']['label']);

        $this->press('time', 'Talk', ['minutes' => 20])->assertStatus(422);
        $this->press('time', 'Talk', ['minutes' => -40])->assertStatus(422);
    }

    public function test_more_time_for_one_past_its_end_counts_from_now(): void
    {
        $this->press('start', 'Talk')->assertOk();
        Carbon::setTestNow('2027-01-03 11:50:20');
        $this->press('time', 'Talk', ['minutes' => -5])->assertStatus(422)->assertJsonPath('response_schema.errors.minutes.0', 'It can\'t end before now.');
        $answer = $this->press('time', 'Talk', ['minutes' => 5, 'later' => 'move'])->assertOk()->json('response_schema.data');
        $this->assertSame(['live 11:00-11:55', 'planned 11:55-12:15', 'planned 12:15-12:55'], array_values(array_slice($this->agenda(), 0, 3)));
        // As on the button, also once it is read from the history.
        $this->assertSame(['Talk +5 min', 'Talk +5 min'], [$answer['rooms'][0]['undo']['label'], $this->room()['undo']['label']]);
        $this->assertSame(1, EventAgendaChange::query()->where('action', MasterList::id('event_agenda_action', 'time'))->count());
    }

    public function test_ending_early_offers_to_bring_the_later_ones_forward(): void
    {
        $this->press('start', 'Talk')->assertOk();
        Carbon::setTestNow('2027-01-03 11:21:30');
        $asked = $this->refusal($this->press('end', 'Talk')->assertJsonPath('message', 'Bring the later sessions forward by 8 min?'), 'choose');
        $this->assertSame([8, 'Tea', '11:22 AM – 11:42 AM', []], [$asked['minutes'], $asked['move']['sessions'][0]['title'], $asked['move']['sessions'][0]['to'], $asked['keep']['sessions']]);

        $this->press('end', 'Talk', ['later' => 'move'])->assertOk();
        $this->assertSame(['Talk' => 'ended 11:00-11:30', 'Tea' => 'planned 11:22-11:42', 'Panel' => 'planned 11:42-12:22', 'Lunch' => 'planned 12:30-13:30'], $this->agenda());

        // Only as planned: nothing is asked when nothing could move.
        Carbon::setTestNow('2027-01-03 11:40:00');
        $this->press('start', 'Panel')->assertOk();
        $this->press('end', 'Panel')->assertOk();
        $this->assertSame('planned 12:30-13:30', $this->agenda()['Lunch']);
    }

    public function test_cancel_and_reschedule(): void
    {
        FakeNotifications::listen();
        EventRegistration::create(['event_id' => $this->event->id, 'user_id' => $this->makeUser()->id, 'name' => 'Rahul Sen', 'status' => EventRegistration::STATUS_REGISTERED]);

        $this->press('cancel', 'Tea')->assertOk();
        $this->assertSame(['cancelled 11:30-11:50', 'planned 11:50-12:30'], array_values(array_slice($this->agenda(), 1, 2)));
        $this->assertSame([['reschedule'], 'cancelled'], [$this->room()['sessions'][1]['buttons'], $this->room()['sessions'][1]['state']]);
        // Everyone registered can be told; it is off until an organisation switches it on.
        $this->assertSame(['event.agenda_session.cancelled'], array_column(FakeNotifications::$sent, 'type'));
        $values = FakeNotifications::$sent[0]['variables'];
        $this->assertSame(['Rahul Sen', 'Tea', 'Sun, 3 Jan 2027 · 11:30 AM UTC', 'Annual Meet', 'Alpha Club'], [$values['name'], $values['session'], $values['time'], $values['event'], $values['organisation']]);

        // Put back on another day, in no room; nobody is told, and the others stay.
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-05T11:00'])->assertStatus(422)->assertJsonValidationErrors(['starts_at'], 'response_schema.errors');
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-04T11:00', 'ends_at' => '2027-01-04T10:00'])->assertStatus(422)->assertJsonValidationErrors(['ends_at'], 'response_schema.errors');
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-04T11:00', 'room' => 'nothing'])->assertStatus(422)->assertJsonValidationErrors(['room'], 'response_schema.errors');
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-04T11:00', 'ends_at' => '2027-01-04T11:20', 'room' => ''])->assertOk()->assertJsonPath('response_schema.data.warnings', []);
        $tea = $this->sessions['Tea']->fresh();
        $this->assertSame(['planned', null, 'Day 2', '2027-01-03 11:30:00'], [$tea->status, $tea->room_id, $tea->day->label, $this->metas('Tea')['planned_starts_at']]);
        $this->assertCount(1, FakeNotifications::$sent);

        // From the list of sessions there is no code to send. Over another one: a warning, it is saved.
        $this->press('reschedule', 'Panel', ['starts_at' => '2027-01-03T11:10', 'ends_at' => '2027-01-03T12:35', 'room' => $this->hall->uid, 'token' => null])->assertOk()
            ->assertJsonPath('response_schema.data.warnings', ['Panel overlaps Talk.', 'Panel overlaps Lunch.']);
        $this->press('reschedule', 'Panel', ['starts_at' => '2027-01-03T11:15', 'token' => 'old'])->assertStatus(409);
    }

    public function test_two_rooms_and_an_old_code(): void
    {
        $library = $this->event->rooms()->create(['name' => 'Library', 'sort' => 2]);
        $this->add('Workshop', '11:00', '11:30', ['room_id' => $library->id]);
        $this->add('Games', '11:30', '12:00', ['room_id' => $library->id]);
        $old = $this->room()['token'];
        $this->press('start', 'Workshop')->assertOk();
        $this->press('time', 'Workshop', ['minutes' => 10, 'later' => 'move'])->assertOk();
        $this->assertSame(['planned 11:40-12:10', 'planned 11:30-11:50'], [$this->agenda()['Games'], $this->agenda()['Tea']]);

        // Someone in the other hall doesn't disturb this one; someone in this one does.
        $this->press('start', 'Talk', ['token' => $old])->assertOk();
        $this->assertSame(['Main hall' => 'Talk: Started', 'Library' => 'Workshop +10 min'], array_column(array_map(fn ($r) => [$r['name'], $r['undo']['label']], $this->board()['rooms']), 1, 0));
        $now = $this->refusal($this->press('end', 'Talk', ['token' => $old])->assertJsonPath('message', 'The agenda changed since.'), 'changed');
        $this->assertSame('now', $now['agenda']['rooms'][0]['sessions'][0]['state']);
        $this->refusal($this->press('end', 'Talk', ['token' => null]), 'changed');
        // A button it doesn't have now.
        $this->refusal($this->press('start', 'Talk'), 'changed');
        // Changed on its own form: another code too.
        $code = $this->room()['token'];
        $this->putJson(self::FOUNDATION.'/business-entity/update/event-agenda-session/'.$this->sessions['Tea']->uid, ['title' => 'Tea', 'starts_at' => '2027-01-03T11:35', 'ends_at' => '2027-01-03T11:50', 'room' => $this->hall->uid])->assertOk();
        $this->assertNotSame($code, $this->room()['token']);
        $this->assertSame('live', $this->sessions['Talk']->fresh()->status);
    }

    public function test_the_history_of_a_press_and_undo(): void
    {
        $this->press('start', 'Talk')->assertOk();
        $before = [$this->agenda(), $this->metas('Talk'), $this->metas('Tea')];
        Activity::query()->delete();
        $this->press('time', 'Talk', ['minutes' => 10, 'later' => 'move'])->assertOk();

        // The press, with every session before and after.
        $change = EventAgendaChange::query()->with(['sessions.metas', 'sessions.agendaSession'])->latest('id')->first();
        $this->assertSame(['time', 'done', 'move', $this->admin->id, $this->hall->id, $this->sessions['Talk']->id],
            [$change->action, $change->status, $change->getMeta('later'), $change->created_by, $change->room_id, $change->session_id]);
        $this->assertSame([
            'Talk' => ['live', 'live', '11:30', '11:40', ['before_started_at' => '2027-01-03 11:10:00']],
            'Tea' => [null, 'planned', '11:50', '12:00', []],
            'Panel' => [null, 'planned', '12:30', '12:40', []],
        ], $change->sessions->mapWithKeys(fn ($row) => [$row->agendaSession->title => [
            $row->before_status, $row->after_status, $row->before_ends_at->format('H:i'), $row->after_ends_at->format('H:i'), $row->metas->pluck('meta_value', 'meta_key')->all(),
        ]])->all());
        $this->assertSame('active', $change->sessions[0]->status);

        // One line in the activity log, without a title or a name.
        $entry = Activity::query()->with('metas')->sole();
        $this->assertSame(['event.agenda_changed', 'events', $this->event->uid], [$entry->action, $entry->record_type, $entry->record_uid]);
        $text = json_encode(ActivityLog::describe($entry));
        $this->assertStringContainsString('Changed the agenda on the day', $text);
        $this->assertStringNotContainsString('Talk', $text);
        $this->assertStringNotContainsString('Asha', $text);

        // Taken back: times, statuses and metas as before; then the press before it can be.
        $undo = $this->room()['undo'];
        $this->assertSame(['uid' => $change->uid, 'label' => 'Talk +10 min'], $undo);
        $answer = $this->send(['action' => 'undo', 'uid' => $undo['uid']])->assertOk()->json('response_schema.data');
        $this->assertSame($before, [$this->agenda(), $this->metas('Talk'), $this->metas('Tea')]);
        $this->assertSame(['undone', $this->admin->id], [$change->fresh()->status, $change->fresh()->updated_by]);
        $this->assertSame('Talk: Started', $answer['rooms'][0]['undo']['label']);
        $this->send(['action' => 'undo', 'uid' => $answer['rooms'][0]['undo']['uid']])->assertOk()->assertJsonPath('response_schema.data.rooms.0.undo', null);
        $this->assertSame(['planned 11:00-11:30', []], [$this->agenda()['Talk'], $this->metas('Talk')]);
        // The same one twice.
        $this->refusal($this->send(['action' => 'undo', 'uid' => $undo['uid']]), 'changed');
    }

    public function test_undo_puts_a_moved_or_cancelled_one_back_and_never_overwrites(): void
    {
        $library = $this->event->rooms()->create(['name' => 'Library', 'sort' => 2]);
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-04T11:00', 'ends_at' => '2027-01-04T11:20', 'room' => $library->uid])->assertOk();
        $this->assertSame('Tea: Rescheduled', $this->room()['undo']['label']);
        $this->send(['action' => 'undo', 'uid' => $this->room()['undo']['uid']])->assertOk();
        $tea = $this->sessions['Tea']->fresh();
        $this->assertSame([$this->hall->id, 'Day 1', '11:30', []], [$tea->room_id, $tea->day->label, $tea->starts_at->format('H:i'), $this->metas('Tea')]);

        $this->press('cancel', 'Tea')->assertOk();
        $uid = $this->room()['undo']['uid'];
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-03T11:30', 'ends_at' => '2027-01-03T11:45', 'room' => $this->hall->uid])->assertOk();
        $this->refusal($this->send(['action' => 'undo', 'uid' => $uid])->assertJsonPath('message', 'The agenda changed since. Use the buttons to set it right.'), 'changed');
        $this->assertSame('planned 11:30-11:45', $this->agenda()['Tea']);

        // The press of another event isn't found here.
        $other = $this->makeEvent($this->club, ['features' => ['schedule']]);
        $this->putJson("/api/foundation/v1/business-entity/update/event-agenda/{$other->uid}", ['action' => 'undo', 'uid' => $uid])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'wait');
    }

    public function test_after_midnight_the_evening_stays_until_it_is_over(): void
    {
        $this->add('Concert', '10:00', null, ['starts_at' => '2027-01-03 23:00:00', 'ends_at' => '2027-01-04 00:10:00']);
        $this->add('Songs', '10:00', null, ['starts_at' => '2027-01-04 00:10:00', 'ends_at' => '2027-01-04 00:40:00']);
        $this->add('Yoga', '10:00', null, ['day_id' => $this->event->days()->where('label', 'Day 2')->value('id'), 'starts_at' => '2027-01-04 09:00:00', 'ends_at' => '2027-01-04 10:00:00']);
        $shown = fn () => [$this->board()['day']['label'], app(AgendaBoard::class)->screen($this->event->fresh())['day']['label']];
        Carbon::setTestNow('2027-01-03 23:30:00');
        $this->press('start', 'Concert')->assertOk();
        // It runs over, ends, and the next one is still to come; then the last one is on.
        foreach (['00:05:00', '00:20:00'] as $time) {
            Carbon::setTestNow("2027-01-04 {$time}");
            $this->assertSame(['Day 1', 'Day 1'], $shown(), $time);
        }
        Carbon::setTestNow('2027-01-04 00:09:00');
        $this->press('end', 'Concert', ['later' => 'keep'])->assertOk();
        $this->assertSame(['Day 1', 'Day 1'], $shown());
        Carbon::setTestNow('2027-01-04 00:12:00');
        $this->assertSame(['Day 1', 'Day 1'], $shown());
        $this->press('start', 'Songs')->assertOk();
        $this->assertSame(['Day 1', 'Day 1'], $shown());
        $this->press('end', 'Songs', ['later' => 'keep'])->assertOk();
        $this->assertSame(['Day 2', 'Day 2'], $shown());
        // One nobody started doesn't keep the evening for ever.
        $this->add('Encore', '10:00', null, ['starts_at' => '2027-01-04 00:45:00', 'ends_at' => '2027-01-04 01:00:00']);
        $this->assertSame(['Day 1', 'Day 1'], $shown());
        Carbon::setTestNow('2027-01-04 01:01:00');
        $this->assertSame(['Day 2', 'Day 2'], $shown());
    }

    public function test_one_the_room_went_on_without_is_over_once_its_time_has_passed(): void
    {
        Carbon::setTestNow('2027-01-03 11:55:00');
        $states = fn () => array_column($this->room()['sessions'], 'state');
        $this->assertSame(['over', 'over', 'now', 'planned'], $states());
        // Nobody pressed anything for the first two: they stay over, the ones after wait for the organiser.
        $this->press('start', 'Panel')->assertOk();
        $this->assertSame(['over', 'over', 'now', 'planned'], $states());
        Carbon::setTestNow('2027-01-03 12:35:00');
        $this->assertSame(['over', 'over', 'now', 'soon'], $states());
        $this->press('end', 'Panel')->assertOk();
        $this->assertSame(['over', 'over', 'over', 'soon'], $states());
        // The website and the app get the same.
        $sessions = $this->getJson("/api/event/v1/public/events/{$this->event->uid}")->assertOk()->json('response_schema.data.schedule.days.0.sessions');
        $this->assertSame([['ended', 'ended', 'ended', 'planned'], [true, true, true, false]], [array_column($sessions, 'status'), array_column($sessions, 'over')]);

        // Skipped before its time had passed: not on, not over yet.
        Carbon::setTestNow('2027-01-03 11:15:00');
        EventAgendaSession::query()->whereKey($this->sessions['Panel']->id)->sole()->update(['status' => EventAgendaSession::STATUS_PLANNED]);
        $this->press('start', 'Tea')->assertOk();
        $this->assertSame(['soon', 'now'], array_slice($states(), 0, 2));
        Carbon::setTestNow('2027-01-03 11:31:00');
        $this->assertSame(['over', 'now'], array_slice($states(), 0, 2));
    }

    public function test_undo_past_midnight_keeps_the_day(): void
    {
        // On the first day, with another one after it, and on the last.
        foreach (['2027-01-03' => 'Day 1', '2027-01-04' => 'Day 2'] as $date => $label) {
            $day = $this->event->days()->where('label', $label)->first();
            foreach (['Concert' => ['23:00', '23:50'], 'Songs' => ['23:50', '23:58']] as $title => [$from, $to]) {
                $this->add($title, '10:00', null, ['day_id' => $day->id, 'room_id' => null, 'starts_at' => "{$date} {$from}:00", 'ends_at' => "{$date} {$to}:00"]);
            }
            Carbon::setTestNow("{$date} 23:40:00");
            $this->press('start', 'Concert')->assertOk();
            $this->press('time', 'Concert', ['minutes' => 15, 'later' => 'move'])->assertOk();
            $undo = $this->press('time', 'Concert', ['minutes' => 5, 'later' => 'move'])->assertOk()->json('response_schema.data.rooms');
            $this->send(['action' => 'undo', 'uid' => collect($undo)->firstWhere('name', null)['undo']['uid']])->assertOk()->assertJsonPath('response_schema.data.day.label', $label);
            $songs = $this->sessions['Songs']->fresh();
            $this->assertSame(['00:05', $label], [$songs->starts_at->format('H:i'), $songs->day?->label]);
        }
    }

    public function test_reschedule_past_midnight_keeps_the_day_while_the_start_stays(): void
    {
        $library = $this->event->rooms()->create(['name' => 'Attic', 'sort' => 9]);
        foreach (['2027-01-03' => 'Day 1', '2027-01-04' => 'Day 2'] as $date => $label) {
            $next = Carbon::parse($date)->addDay()->toDateString();
            $this->add('Songs', '10:00', null, ['day_id' => $this->event->days()->where('label', $label)->value('id'), 'starts_at' => "{$next} 00:05:00", 'ends_at' => "{$next} 00:30:00"]);
            Carbon::setTestNow("{$date} 23:40:00");
            $this->press('reschedule', 'Songs', ['starts_at' => "{$next}T00:05", 'ends_at' => "{$next}T00:30", 'room' => $library->uid])->assertOk();
            $songs = $this->sessions['Songs']->fresh();
            $this->assertSame([$label, $library->id], [$songs->day?->label, $songs->room_id]);
        }
        // Another start: the day of that date, or none.
        $this->press('reschedule', 'Songs', ['starts_at' => '2027-01-05T00:10', 'room' => $library->uid])->assertStatus(422);
        $this->press('reschedule', 'Songs', ['starts_at' => '2027-01-04T23:50', 'room' => $library->uid])->assertOk();
        $this->assertSame('Day 2', $this->sessions['Songs']->fresh()->day?->label);
    }

    public function test_a_room_without_sessions_leaves_its_undo_to_the_new_room(): void
    {
        $library = $this->event->rooms()->create(['name' => 'Library', 'sort' => 2]);
        $this->add('Workshop', '15:00', '15:30', ['room_id' => $library->id]);
        $this->press('start', 'Talk')->assertOk();
        $answer = $this->press('reschedule', 'Workshop', ['starts_at' => '2027-01-03T15:00', 'ends_at' => '2027-01-03T15:30', 'room' => $this->hall->uid])->assertOk()->json('response_schema.data.rooms');
        $this->assertSame([['Main hall'], 'Workshop: Rescheduled'], [array_column($answer, 'name'), $answer[0]['undo']['label']]);
        $this->assertSame($answer[0]['undo'], $this->room()['undo']);

        // Taken back: the hall offers its own last press again.
        $rooms = $this->send(['action' => 'undo', 'uid' => $answer[0]['undo']['uid']])->assertOk()->json('response_schema.data.rooms');
        $this->assertSame([['Main hall', 'Talk: Started'], ['Library', null]], array_map(fn (array $room) => [$room['name'], $room['undo']['label'] ?? null], $rooms));

        // On another day, too.
        $this->press('reschedule', 'Workshop', ['starts_at' => '2027-01-04T15:00', 'ends_at' => '2027-01-04T15:30', 'room' => $library->uid])->assertOk()
            ->assertJsonPath('response_schema.data.rooms.0.undo.label', 'Talk: Started');
        $second = app(AgendaBoard::class)->run($this->event, $this->event->days()->where('label', 'Day 2')->first());
        $this->assertSame([['Library', 'Workshop: Rescheduled']], array_map(fn (array $room) => [$room['name'], $room['undo']['label'] ?? null], $second['rooms']));
    }

    public function test_an_older_press_is_not_offered_while_the_last_one_is_being_written(): void
    {
        $this->press('start', 'Talk')->assertOk();
        Queue::fake();
        $this->press('cancel', 'Tea')->assertOk();
        // For every organiser, not only in the answer to who pressed.
        $undo = $this->room()['undo'];
        $this->assertSame('Tea: Cancelled', $undo['label']);
        $this->refusal($this->send(['action' => 'undo', 'uid' => $undo['uid']]), 'wait');
        app()->call([Queue::pushed(RecordHistoryJob::class)->last(), 'handle']);
        $this->assertSame($undo, $this->room()['undo']);

        // Taken back, and that isn't written yet either: not the same one again, but the one before it.
        $this->send(['action' => 'undo', 'uid' => $undo['uid']])->assertOk();
        $this->assertSame(['done', 'Talk: Started'], [EventAgendaChange::query()->where('uid', $undo['uid'])->first()->status, $this->room()['undo']['label']]);
    }

    public function test_nothing_is_deleted_while_a_press_is_being_written(): void
    {
        $delete = fn (string $what, string $uid) => $this->deleteJson("/api/foundation/v1/{$what}/{$uid}");
        $wait = 'One moment, this is still being saved.';
        $library = $this->event->rooms()->create(['name' => 'Library', 'sort' => 2]);
        Queue::fake();
        $this->press('reschedule', 'Tea', ['starts_at' => '2027-01-03T14:00', 'ends_at' => '2027-01-03T14:20', 'room' => $library->uid])->assertOk();
        // The sessions and rooms it names, or not: it isn't known which.
        foreach ([['business-entity/delete/event-agenda-session', $this->sessions['Tea']], ['business-entity/delete/event-agenda-session', $this->sessions['Panel']], ['entity/delete/event_rooms', $library]] as [$what, $record]) {
            $this->refusal($delete($what, $record->uid)->assertJsonPath('message', $wait), 'wait');
        }
        // In the Agenda step too.
        $schedule = app(EventSchedule::class);
        $this->assertSame(['agenda' => $wait], $schedule->agendaProblems([], $this->event->starts_at, $this->event->ends_at, $this->event, $schedule->agendaToken($this->event)));

        app()->call([Queue::pushed(RecordHistoryJob::class)->last(), 'handle']);
        $delete('business-entity/delete/event-agenda-session', $this->sessions['Panel']->uid)->assertOk();
        // The press is there to take back; that is written a moment later, too.
        $this->send(['action' => 'undo', 'uid' => $this->room()['undo']['uid']])->assertOk();
        $this->refusal($delete('entity/delete/event_rooms', $library->uid), 'wait');
        app()->call([Queue::pushed(RecordHistoryJob::class)->last(), 'handle']);
        $delete('entity/delete/event_rooms', $library->uid)->assertOk();
        $delete('business-entity/delete/event-agenda-session', $this->sessions['Tea']->uid)->assertOk();
        $this->assertSame(['undone', null], [EventAgendaChange::query()->sole()->status, EventAgendaChange::query()->sole()->session_id]);
    }

    public function test_the_history_is_written_by_a_job_and_undo_waits_for_it(): void
    {
        Queue::fake();
        $undo = $this->press('start', 'Talk')->assertOk()->json('response_schema.data.rooms.0.undo');
        $this->assertSame(['live 11:00-11:30', 0, 0], [$this->agenda()['Talk'], EventAgendaChange::query()->count(), Activity::query()->where('action', 'event.agenda_changed')->count()]);
        $this->refusal($this->send(['action' => 'undo', 'uid' => $undo['uid']])->assertJsonPath('message', 'One moment, this is still being saved.'), 'wait');

        // A minute later, by nobody signed in: the person and the time of the press.
        $job = Queue::pushed(RecordHistoryJob::class)->sole();
        auth()->forgetGuards();
        Carbon::setTestNow('2027-01-03 11:11:00');
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $change = EventAgendaChange::query()->sole();
        $this->assertSame([$undo['uid'], $this->admin->id, '11:10'], [$change->uid, $change->created_by, $change->created_at->format('H:i')]);
        $this->actingAs($this->admin)->send(['action' => 'undo', 'uid' => $undo['uid']])->assertOk();
    }

    public function test_only_who_manages_the_event(): void
    {
        foreach ([$this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Other'), 'admin')] as $user) {
            $this->actingAs($user);
            $this->press('start', 'Talk')->assertNotFound();
        }
        // The history itself is closed, and other ways of saving too.
        $this->actingAs($this->admin);
        $this->deleteJson("/api/foundation/v1/business-entity/delete/event-agenda/{$this->event->uid}")->assertNotFound();
        $this->postJson('/api/foundation/v1/business-entity/store/event-agenda-change', ['change__action' => 'start'])->assertForbidden();
        // Values a page sends are never saved.
        $this->press('start', 'Talk', ['sessions' => [['uid' => $this->sessions['Tea']->uid, 'title' => 'Mine']]])->assertOk();
        $this->assertSame('Tea', $this->sessions['Tea']->fresh()->title);
        // A session of another event.
        $other = $this->makeEvent($this->club, ['features' => ['schedule']]);
        $this->putJson("/api/foundation/v1/business-entity/update/event-agenda/{$other->uid}", ['action' => 'start', 'session' => $this->sessions['Tea']->uid, 'token' => 'x'])->assertNotFound();
        $this->event->update(['feature_schedule' => false]);
        $this->press('end', 'Talk')->assertNotFound();
    }

    public function test_the_public_event_says_what_is_on(): void
    {
        $sessions = fn () => collect($this->getJson("/api/event/v1/public/events/{$this->event->uid}")->assertOk()->json('response_schema.data.schedule.days.0.sessions'))
            ->mapWithKeys(fn (array $s) => [$s['title'] => [$s['status'], $s['over'], $s['planned_starts_at'], $s['planned_ends_at']]])->all();
        // Nobody presses anything: by the clock.
        $this->assertSame([['live', false, null, null], ['planned', false, null, null]], array_values(array_slice($sessions(), 0, 2)));
        Carbon::setTestNow('2027-01-03 11:45:00');
        $this->assertSame([['ended', true, null, null], ['live', false, null, null]], array_values(array_slice($sessions(), 0, 2)));

        Carbon::setTestNow('2027-01-03 11:10:00');
        $this->press('start', 'Talk')->assertOk();
        $this->press('time', 'Talk', ['minutes' => 10, 'later' => 'keep'])->assertOk();
        $this->press('cancel', 'Panel')->assertOk();
        Carbon::setTestNow('2027-01-03 11:55:00');
        $this->assertSame([
            'Talk' => ['live', false, null, '2027-01-03T11:30:00Z'],
            'Tea' => ['planned', false, '2027-01-03T11:30:00Z', null],
            'Panel' => ['cancelled', true, null, null],
            'Lunch' => ['planned', false, null, null],
        ], $sessions());

        // Nobody ended it: over 3 hours after its expected end (a setting).
        Carbon::setTestNow('2027-01-03 14:39:00');
        $this->assertSame('live', $sessions()['Talk'][0]);
        Carbon::setTestNow('2027-01-03 14:41:00');
        $this->assertSame(['ended', true], array_slice($sessions()['Talk'], 0, 2));
        $this->assertSame(3, ConfProvider::from(Module::EVENT)->agenda_end_after_hours);
    }

    public function test_reserving_at_a_cancelled_or_an_open_ended_session(): void
    {
        $schedule = app(EventSchedule::class);
        $registration = EventRegistration::create(['event_id' => $this->event->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED])->setRelation('event', $this->event);
        // No end: until the next one starts, not over the moment it starts.
        $walk = $this->add('Walk', '11:05', null, ['capacity' => 10, 'room_id' => null]);
        $this->assertTrue($schedule->reserve($registration, $walk)->exists);
        $this->add('Songs', '11:09', '12:00', ['room_id' => null]);
        $this->assertTrue($walk->fresh()->isOver());

        $quiz = $this->add('Quiz', '13:00', '14:00', ['capacity' => 10, 'room_id' => null]);
        $schedule->reserve($registration, $quiz);
        $this->press('cancel', 'Quiz')->assertOk();
        $this->assertSame(1, $schedule->reservedSeats($quiz));
        $mine = collect($schedule->mySchedule($registration))->firstWhere('title', 'Quiz');
        $this->assertSame(['cancelled', 1, 'Day 1'], [$mine['status'], $mine['reserved'], $mine['day']]);
        $this->assertStringNotContainsString('Quiz', implode(' ', $schedule->doorPlaces($this->event)));
        $this->expectExceptionMessage('This session is cancelled.');
        $schedule->reserve($registration, $quiz->fresh());
    }
}
