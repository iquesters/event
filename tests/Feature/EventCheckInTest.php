<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\TestCase;

/** Check-in at the entrance: everyone on a pass is shown, and each one is checked in by themselves. */
class EventCheckInTest extends TestCase
{
    use WithCrew;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        Carbon::setTestNow('2027-01-03 13:04:00');
        $this->event = $this->makeEvent($this->club);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function look(string $code, ?Event $event = null): TestResponse
    {
        return $this->postJson('/events/manage/'.($event ?? $this->event)->uid.'/check-in', ['code' => $code]);
    }

    /** A paid pass: each one has a name. */
    private function named(array $names, array $attributes = []): EventRegistration
    {
        $pass = $this->registered($this->event, ['guests' => count($names) - 1, 'name' => $names[0]] + $attributes);
        $pass->savePeople(array_map(fn (string $name) => ['name' => $name], $names));

        return $pass->fresh();
    }

    /** The rows as the page shows them: [name, when or nothing]. */
    private function rows(TestResponse $answer): array
    {
        return array_map(fn (array $row) => [$row['name'], $row['done']], $answer->json('response_schema.data.people'));
    }

    public function test_each_person_is_checked_in_by_themselves_and_who_is_still_to_come_is_first(): void
    {
        $pass = $this->named(['Asha Rao', 'Ravi Rao', 'Mina Rao', 'Tuli Rao']);
        $this->registered($this->event, ['name' => 'Bina']);
        $this->actingAs($crew = $this->crew($this->event, [EventCrew::CHECK_IN]));
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertOk()->assertSee('Scan Pass')->assertSeeInOrder(['class="breadcrumb"', route('events.crew.show', $this->event->uid), 'Crew', 'Check-in'], false)->assertDontSee('ui-page-tabs')->assertViewHas('counts', fn (array $counts) => $counts['checked_in'] === 0 && $counts['expected'] === 5)->assertSeeInOrder(['id="scan-numbers"', 'Scan Pass', 'start: { counts: {'], false);

        // The scan shows everyone by name and saves nothing. The QR's link, or in capitals: the same.
        $seen = $this->look('https://example.com/r/'.strtoupper($pass->uid))->assertOk()
            ->assertJsonPath('response_schema.data.title', '4 people')->assertJsonPath('response_schema.data.short_code', $pass->fresh()->short_code);
        $this->assertSame([['Asha Rao', null], ['Ravi Rao', null], ['Mina Rao', null], ['Tuli Rao', null]], $this->rows($seen));
        $this->assertSame(0, EventPersonCheckIn::query()->count());

        // Two of the four come.
        $this->checkIn($pass, 1)->assertOk()->assertJsonPath('message', 'Ravi Rao is checked in.')->assertJsonPath('response_schema.data.counts', ['checked_in' => 1, 'expected' => 5]);
        Carbon::setTestNow('2027-01-03 13:05:00');
        $this->checkIn($pass, 0)->assertOk()->assertJsonPath('response_schema.data.people.1.done', null)->assertJsonPath('response_schema.data.people.2.name', 'Asha Rao');
        $row = EventPersonCheckIn::query()->where('person', 1)->sole();
        $this->assertSame([$pass->id, 'checked_in', '2027-01-03 13:04:00', $crew->id, $crew->id, null, null],
            [$row->registration_id, $row->status, (string) $row->checked_in_at, $row->checked_in_by, (int) $row->created_by, $row->day_id, $row->agenda_session_id]);
        // The pass itself: when its first person came.
        $this->assertSame('2027-01-03 13:04:00', (string) $pass->fresh()->checked_in_at);

        // Scanned again later: the other two are first, below them who is in and since when.
        Carbon::setTestNow('2027-01-03 15:00:00');
        $this->assertSame([['Mina Rao', null], ['Tuli Rao', null], ['Asha Rao', 'Checked in 3 Jan, 1:05 PM'], ['Ravi Rao', 'Checked in 3 Jan, 1:04 PM']], $this->rows($this->look($pass->uid)));
        // Also on a phone whose browser says "24-hour".
        $this->withCredentials()->withUnencryptedCookie('iq_fmt', 'dmy-24');
        $this->assertSame('Checked in 3 Jan, 1:05 PM', $this->rows($this->look($pass->uid))[2][1]);

        // The same slide twice, or another door was quicker: once, and the page gets the pass as it is.
        $this->checkIn($pass, 0)->assertStatus(409)->assertJsonPath('message', 'Asha Rao is checked in already.')->assertJsonPath('response_schema.errors.code', 'already')->assertJsonPath('response_schema.errors.people.2.name', 'Asha Rao');
        foreach ([4, -1, 'x', null] as $nobody) {
            $this->checkIn($pass, $nobody)->assertStatus(422);
        }
        $this->assertSame(2, EventPersonCheckIn::query()->count());
    }

    public function test_a_free_pass_names_only_who_registered_and_one_person_is_one_row(): void
    {
        $this->actingAs($this->admin);
        $pass = $this->registered($this->event, ['guests' => 2]);
        $this->assertSame([['Asha Rao', null], ['Guest 1', null], ['Guest 2', null]], $this->rows($this->look($pass->uid)));
        $this->checkIn($pass, 2)->assertOk()->assertJsonPath('message', 'Guest 2 is checked in.');

        $one = $this->registered($this->event, ['name' => 'Bina']);
        $this->look($one->uid)->assertOk()->assertJsonPath('response_schema.data.title', '1 person');
    }

    public function test_only_an_admin_can_undo_and_only_that_person(): void
    {
        $pass = $this->named(['Asha Rao', 'Ravi Rao']);
        $crew = $this->crew($this->event, [EventCrew::CHECK_IN]);
        $this->actingAs($crew);
        $this->checkIn($pass, 0)->assertOk();
        Carbon::setTestNow('2027-01-03 13:10:00');
        $this->checkIn($pass, 1)->assertOk();
        $this->checkIn($pass, 0, ['undo' => true])->assertNotFound();
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertOk()->assertSee('undo: false ?', false);

        $this->actingAs($this->admin);
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertOk()->assertSee('undo: true ?', false)
            ->assertSeeInOrder(['class="breadcrumb"', route('events.manage.attendees', $this->event->uid), 'Attendees', 'Check-in'], false);
        $this->checkIn($pass, 0, ['undo' => true])->assertOk()->assertJsonPath('message', 'Check-in undone for Asha Rao.')->assertJsonPath('response_schema.data.counts.checked_in', 1);
        // The pass's own time is the next one's; the undone row stays, with who undid it.
        $this->assertSame('2027-01-03 13:10:00', (string) $pass->fresh()->checked_in_at);
        $row = EventPersonCheckIn::query()->where('person', 0)->sole();
        $this->assertSame(['undone', $crew->id, $this->admin->id], [$row->status, $row->checked_in_by, (int) $row->updated_by]);
        $this->checkIn($pass, 0, ['undo' => true])->assertStatus(409)->assertJsonPath('message', 'Asha Rao is not checked in.');
        $this->checkIn($pass, 1, ['undo' => true])->assertOk();
        $this->assertNull($pass->fresh()->checked_in_at);

        // And in again.
        $this->actingAs($crew);
        $this->checkIn($pass, 0)->assertOk();
        $this->assertSame([['Ravi Rao', null], ['Asha Rao', 'Checked in 3 Jan, 1:10 PM']], $this->rows($this->look($pass->uid)));
    }

    public function test_unpaid_other_event_and_unknown_passes_are_turned_away(): void
    {
        $unpaid = $this->registered($this->event, ['status' => EventRegistration::STATUS_AWAITING_PAYMENT]);
        $foreign = $this->registered($this->makeEvent($this->club, ['title' => 'Another']));
        $this->actingAs($this->admin);
        $refused = fn (string $code, string $why) => $this->look($code)->assertStatus(422)->assertJsonPath('response_schema.errors.code', $why);
        $refused($unpaid->uid, 'not_confirmed')->assertJsonPath('message', 'Not paid yet: Asha Rao still has to pay.');
        $refused($foreign->uid, 'other_event');
        $refused('01HZZZZZZZZZZZZZZZZZZZZZZZ', 'not_found');
        $refused('nonsense', 'not_found');
        // Nor saved, when the page was open meanwhile.
        $this->checkIn($unpaid, 0)->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'not_confirmed');
        $this->assertSame(0, EventPersonCheckIn::query()->count());
    }

    public function test_only_the_event_managers_and_its_check_in_crew_may_check_in(): void
    {
        $pass = $this->registered($this->event);
        $others = [$this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Others'), 'admin'), $this->crew($this->event, [EventCrew::ATTENDEES]), $this->crew($this->makeEvent($this->club), [EventCrew::CHECK_IN])];
        foreach ($others as $user) {
            $this->actingAs($user);
            $this->assertContains($this->get("/events/manage/{$this->event->uid}/check-in")->getStatusCode(), [403, 404]);
            $this->assertContains($this->look($pass->uid)->getStatusCode(), [403, 404]);
            $this->checkIn($pass, 0)->assertNotFound();
        }
        $this->assertSame(0, EventPersonCheckIn::query()->count());
        // Nothing else of the pass or its check-ins can be written.
        $this->actingAs($this->admin);
        $this->putJson(self::FOUNDATION.'/business-entity/update/event-check-in/'.$pass->uid, ['person' => 0, 'pass__checked_in_at' => '2020-01-01 00:00:00', 'people' => []])->assertOk();
        $this->assertSame('2027-01-03 13:04:00', (string) $pass->fresh()->checked_in_at);
        $this->postJson(self::FOUNDATION.'/business-entity/store/event-check-in', ['person' => 0])->assertNotFound();
        $this->deleteJson(self::FOUNDATION.'/business-entity/delete/event-check-in/'.$pass->uid)->assertNotFound();
    }

    /** Checked in before each person was: the pass's people, at the same place and time. Stopped halfway, it goes on. */
    public function test_check_ins_from_before_are_copied_person_by_person(): void
    {
        $days = $this->makeEvent($this->club, ['feature_schedule' => true, 'location_type' => 'hybrid', 'online_url' => 'https://meet.example.test', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-04 18:00:00']);
        app(EventSchedule::class)->syncDays($days);
        [$one, $two] = $days->days()->get()->all();
        $talk = $days->agendaSessions()->create(['title' => 'Talk', 'starts_at' => '2027-01-03 11:00:00', 'capacity' => 9]);
        $family = $this->registered($days, ['guests' => 2, 'attend_mode' => 'in_person', 'online_people' => 1, 'checked_in_at' => '2027-01-03 10:01:00']);
        $family->savePeople([['name' => 'Asha', 'attend_mode' => 'in_person'], ['name' => 'Ravi', 'attend_mode' => 'online'], ['name' => 'Mina', 'attend_mode' => 'in_person']]);
        foreach ([[$one, '2027-01-03 10:01:00', $this->admin->id], [$two, '2027-01-04 10:02:00', null]] as [$day, $at, $by]) {
            DB::table('event_day_checkins')->insert(['day_id' => $day->id, 'registration_id' => $family->id, 'checked_in_at' => $at, 'checked_in_by' => $by]);
        }
        DB::table('event_agenda_session_reservations')->insert(['session_id' => $talk->id, 'registration_id' => $family->id, 'seats' => 1, 'checked_in_at' => '2027-01-03 11:03:00']);
        $free = $this->registered($this->event, ['guests' => 1, 'checked_in_at' => '2027-01-02 09:00:00']);
        $this->registered($this->event);

        $migration = require __DIR__.'/../../database/migrations/2026_12_30_000001_create_event_person_checkins_tables.php';
        $migration->down();
        // Stopped before the second day's; then once more, though all is there.
        $day = 0;
        DB::connection()->beforeExecuting(function (string $query) use (&$day) {
            if (str_starts_with($query, 'insert into `event_person_checkins`') && ++$day === 2) {
                throw new \RuntimeException('Stopped halfway');
            }
        });
        try {
            $migration->up();
            $this->fail('It did not stop.');
        } catch (\RuntimeException) {
        }
        $migration->up();
        $migration->up();
        $rows = EventPersonCheckIn::query()->in()->orderBy('checked_in_at')->orderBy('person')->get();
        $this->assertSame([
            [$free->id, 0, null, null, '2027-01-02 09:00:00', null],
            [$free->id, 1, null, null, '2027-01-02 09:00:00', null],
            [$family->id, 0, $one->id, null, '2027-01-03 10:01:00', $this->admin->id],
            [$family->id, 2, $one->id, null, '2027-01-03 10:01:00', $this->admin->id],
            [$family->id, 0, null, $talk->id, '2027-01-03 11:03:00', null],
            [$family->id, 0, $two->id, null, '2027-01-04 10:02:00', null],
            [$family->id, 2, $two->id, null, '2027-01-04 10:02:00', null],
        ], $rows->map(fn (EventPersonCheckIn $r) => [$r->registration_id, $r->person, $r->day_id, $r->agenda_session_id, (string) $r->checked_in_at, $r->checked_in_by])->all());
        $this->assertSame([$one->id => 2, $two->id => 2], app(EventSchedule::class)->dayAttendance($days));
    }
}
