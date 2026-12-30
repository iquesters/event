<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\ScheduleForms;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Organisation\Models\Organisation;

/** The Agenda step of the event form: its items are the event's sessions, saved with the event. */
class AgendaStepTest extends TestCase
{
    private Organisation $club;

    private $admin;

    private Carbon $first;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EventSeeder::class);
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
        $this->first = now()->addWeek()->startOfDay();
    }

    private function at(int $day, int $hour, int $minute = 0): string
    {
        return $this->first->copy()->addDays($day - 1)->setTime($hour, $minute)->format('Y-m-d\TH:i');
    }

    /** What the event form sends: two days, 10:00 on the first to 18:00 on the second. */
    private function form(array $extra = []): array
    {
        return $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Book Fair', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => $this->at(1, 10), 'ends_at' => $this->at(2, 18),
            'venue' => 'Town Hall', 'registration_open' => true, 'features' => ['schedule'],
        ];
    }

    private function item(string $title, string $from, string $to, array $extra = []): array
    {
        return $extra + ['uid' => '', 'title' => $title, 'starts_at' => $from, 'ends_at' => $to, 'room' => '', 'speakers' => '', 'is_fixed' => false];
    }

    /** An event with a talk and lunch in the main hall, made by the form. */
    private function fair(): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $this->form(['agenda_token' => '', 'agenda' => [
            $this->item('Talk', $this->at(1, 11), $this->at(1, 12), ['room' => 'Main hall', 'speakers' => 'Asha Rao, Dev Sen']),
            $this->item('Lunch', $this->at(1, 13), $this->at(1, 14), ['room' => ' main HALL ', 'is_fixed' => true]),
        ]]))->assertCreated();

        return Event::query()->latest('id')->firstOrFail();
    }

    /** The event as the form gets it. */
    private function opened(Event $event): array
    {
        return $this->actingAs($this->admin)->getJson("/events/manage/data/{$event->uid}")->assertOk()->json('response_schema.data');
    }

    private function sessionNamed(Event $event, string $title): ?EventAgendaSession
    {
        return $event->agendaSessions()->where('title', $title)->first();
    }

    private function reserve(EventAgendaSession $session): void
    {
        $registration = $session->event->registrations()->create(['user_id' => $this->memberOf($this->club)->id, 'status' => EventRegistration::STATUS_REGISTERED]);
        $session->update(['capacity' => 20]);
        $session->reservations()->create(['registration_id' => $registration->id, 'seats' => 1]);
    }

    public function test_a_new_event_gets_its_agenda_and_the_form_gives_it_back(): void
    {
        $event = $this->fair();

        // One room, whatever the capitals and spaces.
        $this->assertSame(['Main hall'], $event->rooms()->pluck('name')->all());
        $talk = $this->sessionNamed($event, 'Talk');
        $this->assertSame(['Asha Rao', 'Dev Sen'], $talk->speakerNames());
        $this->assertSame($event->days()->first()->id, $talk->day_id);
        $this->assertFalse($talk->is_fixed);
        $this->assertTrue($this->sessionNamed($event, 'Lunch')->is_fixed);

        $data = $this->opened($event);
        $this->assertSame(['Talk', 'Lunch'], array_column($data['agenda'], 'title'));
        $this->assertSame($talk->uid, $data['agenda'][0]['uid']);
        $this->assertSame($this->at(1, 11), $data['agenda'][0]['starts_at']);
        $this->assertSame('Main hall', $data['agenda'][0]['room']);
        $this->assertSame('Asha Rao, Dev Sen', $data['agenda'][0]['speakers']);
        $this->assertNotEmpty($data['agenda_token']);
        // The opened event shows the same clock as the form, also to someone in another zone.
        $this->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata');
        $record = $this->opened($event);
        $local = $talk->starts_at->copy()->setTimezone('Asia/Kolkata');
        $this->assertSame($local->format('Y-m-d\TH:i'), $record['agenda'][0]['starts_at']);
        $this->assertStringContainsString($local->format('g:i A'), $record['agenda_list'][0]['when']);
        $this->assertStringContainsString($talk->ends_at->copy()->setTimezone('Asia/Kolkata')->format('g:i A'), $record['agenda_list'][0]['when']);
        // The list doesn't read each event's agenda.
        $this->assertArrayNotHasKey('agenda', $this->getJson('/events/manage/data')->assertOk()->json('response_schema.data.0'));
    }

    public function test_agenda_can_be_switched_on_for_an_existing_event(): void
    {
        foreach (['Without items', 'With an item'] as $i => $title) {
            $this->actingAs($this->admin)->postJson('/events/manage', $this->form(['title' => $title, 'features' => []]))->assertCreated();
            $event = Event::query()->where('title', $title)->firstOrFail();
            $data = $this->opened($event);
            $this->assertSame([], $data['agenda']);
            $this->assertNotEmpty($data['agenda_token']);

            $items = $i ? [$this->item('Talk', $this->at(1, 11), $this->at(1, 12))] : [];
            $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => $title, 'agenda_token' => $data['agenda_token'], 'agenda' => $items]))->assertOk();
            $this->assertTrue($event->fresh()->feature_schedule);
            $this->assertSame(2, $event->days()->count());
            $this->assertSame($i, $event->agendaSessions()->count());
        }
    }

    public function test_a_session_form_opened_before_a_press_is_refused(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $open = fn () => $this->getJson("/events/manage/{$event->uid}/schedule/sessions/{$talk->uid}")->assertOk()->json('response_schema.data');
        $form = $open();
        // The form sends it: a hidden field of the edit form, not of the Add form.
        $this->assertContains('agenda_token', array_column(ScheduleForms::session(false)['fields'], 'id'));
        $this->assertNotContains('agenda_token', array_column(ScheduleForms::session(true)['fields'], 'id'));

        // Somebody presses +10 min meanwhile.
        $talk->update(['ends_at' => $talk->ends_at->copy()->addMinutes(10)]);
        $answer = $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", ['title' => 'Old form'] + $form)->assertStatus(422);
        $this->assertStringContainsString('The agenda changed meanwhile.', $answer->getContent());
        $this->assertSame('Talk', $talk->fresh()->title);
        $this->assertSame($this->at(1, 12, 10), $open()['ends_at']);

        // Opened again: saved, and the answer lets the same form save once more.
        $saved = $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", ['title' => 'Opening talk'] + $open())->assertOk()->json('response_schema.data');
        $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", ['title' => 'Talk'] + $saved)->assertOk();
        $this->assertSame('Talk', $talk->fresh()->title);
    }

    public function test_a_session_opened_from_the_list_is_read_again(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        // A row of the list has no token: the form reads its session from here instead.
        $this->assertArrayNotHasKey('agenda_token', $this->getJson("/events/manage/{$event->uid}/schedule/sessions")->assertOk()->json('response_schema.data.0'));
        $url = str_replace('{uid}', $talk->uid, ScheduleForms::session(false)['dataEndpoint']);
        $this->assertArrayNotHasKey('dataEndpoint', ScheduleForms::session(true));
        $form = $this->getJson($url)->assertOk()->json('response_schema.data');
        $this->assertSame(['Talk', $this->at(1, 11), app(EventSchedule::class)->agendaToken($event)], [$form['title'], $form['starts_at'], $form['agenda_token']]);
        $talk->update(['ends_at' => $talk->ends_at->copy()->addMinutes(10)]);
        $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", $form)->assertStatus(422);

        // For whom may change it.
        foreach ([$this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Beta Club'), 'admin')] as $other) {
            $this->assertContains($this->actingAs($other)->getJson($url)->status(), [403, 404]);
            $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", $form)->assertNotFound();
        }
        $event->update(['feature_schedule' => false]);
        $this->actingAs($this->admin)->getJson($url)->assertNotFound();
    }

    public function test_saving_locks_the_event_before_its_days_as_registering_does(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $data = $this->opened($event);
        $own = $this->getJson("/events/manage/sessions/{$talk->uid}")->json('response_schema.data');
        $locked = [];
        DB::listen(function ($query) use (&$locked) {
            if (preg_match('/from `(\w+)`.* for update$/', $query->sql, $table)) {
                $locked[] = $table[1];
            }
        });
        $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$talk->uid}", $own)->assertOk();
        $this->assertSame(['events', 'event_days'], array_slice($locked, 0, 2));
        $locked = [];
        $this->putJson("/events/manage/{$event->uid}", $this->form(['agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]))->assertOk();
        $this->assertSame(['events', 'event_days'], array_slice($locked, 0, 2));
    }

    public function test_the_times_can_be_read_in_the_edit_panel_too(): void
    {
        $steps = collect(EventForms::details()['fields'])->where('id', 'agenda');
        $in = fn (string $mode) => $steps->filter(fn (array $field) => in_array($mode, $field['showIn'], true))->sole()['fields'];
        // Half as wide as the create window: two in a row, not three. The same fields.
        $this->assertSame([6, 6], array_column(array_filter($in('edit'), fn (array $field) => in_array($field['id'], ['starts_at', 'ends_at'], true)), 'size'));
        $this->assertSame([], array_column($in('create'), 'size'));
        $this->assertSame($in('create'), $in('view'));
        $this->assertSame($in('create'), array_map(fn (array $field) => array_diff_key($field, ['size' => 1]), $in('edit')));
    }

    public function test_the_sessions_list_reads_the_agenda_once(): void
    {
        $event = $this->fair();
        $this->sessionNamed($event, 'Talk')->update(['status' => EventAgendaSession::STATUS_CANCELLED]);

        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += (int) str_contains($query->sql, 'from `event_agenda_sessions` where `event_agenda_sessions`.`event_id`');
        });
        $rows = $this->getJson("/events/manage/{$event->uid}/schedule/sessions")->assertOk()->json('response_schema.data');
        $this->assertSame(['Talk', 'Lunch'], array_column($rows, 'title'));
        $this->assertSame(['Cancelled', 'Planned'], array_column($rows, 'status_label'));
        $this->assertSame(['Day 1', 'Day 1'], array_column($rows, 'day_label'));
        $this->assertSame(1, $reads);
    }

    public function test_editing_changes_adds_and_removes_items_and_keeps_what_the_step_does_not_show(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $talk->update(['description' => 'About old books', 'online_url' => 'https://example.test/talk']);
        $this->reserve($talk);

        $data = $this->opened($event);
        $data['agenda'][0]['title'] = 'Opening talk';
        unset($data['agenda'][1]);
        $data['agenda'][] = $this->item('Workshop', $this->at(2, 11), $this->at(2, 12), ['room' => 'Hall B']);
        $this->putJson("/events/manage/{$event->uid}", $this->form(['agenda_token' => $data['agenda_token'], 'agenda' => array_values($data['agenda'])]))->assertOk();

        $this->assertSame(['Opening talk', 'Workshop'], $event->agendaSessions()->pluck('title')->all());
        $this->assertSame(['Hall B', 'Main hall'], $event->rooms()->pluck('name')->sort()->values()->all());
        $talk->refresh();
        $this->assertSame('Opening talk', $talk->title);
        $this->assertSame('About old books', $talk->description);
        $this->assertSame('https://example.test/talk', $talk->online_url);
        $this->assertSame(20, $talk->capacity);
        $this->assertSame(1, app(EventSchedule::class)->reservedSeats($talk));

        // A form without the step (an older one) leaves the agenda alone; an emptied step empties it, once nobody has seats.
        $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => 'Book Fair 2']))->assertOk();
        $this->assertSame(2, $event->agendaSessions()->count());
        $talk->reservations()->delete();
        $this->putJson("/events/manage/{$event->uid}", $this->form(['agenda_token' => $this->opened($event)['agenda_token']]))->assertOk();
        $this->assertSame(0, $event->agendaSessions()->count());
    }

    public function test_an_item_with_reserved_seats_cannot_be_removed(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $this->reserve($talk);

        $data = $this->opened($event);
        $answer = $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => 'Changed', 'agenda_token' => $data['agenda_token'], 'agenda' => [$data['agenda'][1]]]))
            ->assertStatus(422)->assertJsonValidationErrors('agenda');
        $this->assertStringContainsString('Cancel it instead.', $answer->json('errors.agenda.0'));
        $this->assertSame('Book Fair', $event->fresh()->title);
        $this->assertSame(2, $event->agendaSessions()->count());

        // The same on Days and sessions; one without seats can go.
        $this->deleteJson(self::FOUNDATION."/business-entity/delete/event-agenda-session/{$talk->uid}")->assertStatus(409)->assertJsonPath('message', "People reserved seats at Talk, so it can't be deleted. Cancel it instead.");
        $this->deleteJson(self::FOUNDATION."/business-entity/delete/event-agenda-session/{$this->sessionNamed($event, 'Lunch')->uid}")->assertOk();
        $this->assertSame(['Talk'], $event->agendaSessions()->pluck('title')->all());
    }

    public function test_an_item_that_never_had_an_end_may_stay_without(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $talk->update(['ends_at' => null]);
        $save = function (array $changes) use ($event) {
            $data = $this->opened($event);

            return $this->putJson("/events/manage/{$event->uid}", $this->form(['agenda_token' => $data['agenda_token'], 'agenda' => array_replace_recursive($data['agenda'], $changes)]));
        };

        $save([['title' => 'Opening talk']])->assertOk();
        $save([['starts_at' => $this->at(1, 11, 30)]])->assertOk();
        $this->assertSame(['Opening talk', null, $this->at(1, 11, 30)], [$talk->fresh()->title, $talk->fresh()->ends_at, $this->opened($event)['agenda'][0]['starts_at']]);
        // One that has an end needs one.
        $save([1 => ['ends_at' => '']])->assertStatus(422)->assertJsonPath('errors', ['agenda.1.ends_at' => ['When does it end?']]);
    }

    public function test_an_item_outside_the_events_days_does_not_stop_other_changes(): void
    {
        // Moved past midnight of the last day on the day itself; the other one is on a day the event doesn't have any more.
        $event = $this->fair();
        $lunch = $this->sessionNamed($event, 'Lunch');
        $day = $event->days()->orderByDesc('date')->first();
        $lunch->update(['day_id' => $day->id, 'starts_at' => $this->at(3, 0, 5), 'ends_at' => $this->at(3, 0, 30)]);
        $data = $this->opened($event);
        $data['agenda'][0]['title'] = 'Opening talk';
        $form = fn (array $data, array $extra = []) => $this->form($extra + ['agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]);
        $this->putJson("/events/manage/{$event->uid}", $form($data))->assertOk();
        $this->sessionNamed($event, 'Opening talk')->update(['day_id' => $day->id, 'starts_at' => $this->at(2, 11), 'ends_at' => $this->at(2, 12)]);
        $this->putJson("/events/manage/{$event->uid}", $form($this->opened($event), ['title' => 'Short fair', 'ends_at' => $this->at(1, 18)]))->assertOk();
        $this->assertSame(['Short fair', $this->at(3, 0, 5), $day->id], [$event->fresh()->title, $this->opened($event)['agenda'][1]['starts_at'], $lunch->fresh()->day_id]);

        // The same on its own form; another time must be on one of the days.
        $own = $this->getJson("/events/manage/{$event->uid}/schedule/sessions/{$lunch->uid}")->assertOk()->json('response_schema.data');
        $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$lunch->uid}", ['title' => 'Night snack'] + $own)->assertOk();
        $this->assertSame([$day->id, 'Night snack'], [$lunch->fresh()->day_id, $lunch->fresh()->title]);
        // Its end can change there where the event's end allows it, and it stays on its day.
        $data = $this->opened($event);
        $data['agenda'][1]['ends_at'] = $this->at(3, 0, 45);
        $this->putJson("/events/manage/{$event->uid}", $form($data, ['ends_at' => $this->at(1, 18)]))->assertStatus(422)->assertJsonValidationErrors('agenda.1.ends_at')->assertJsonMissingValidationErrors('agenda.1.starts_at');
        $this->putJson("/events/manage/{$event->uid}", $form($data, ['ends_at' => '']))->assertOk();
        $this->assertSame([$day->id, $this->at(3, 0, 45)], [$lunch->fresh()->day_id, $this->opened($event)['agenda'][1]['ends_at']]);
        $data = $this->opened($event);
        $data['agenda'][1]['starts_at'] = $this->at(3, 0, 10);
        $this->putJson("/events/manage/{$event->uid}", $form($data, ['ends_at' => $this->at(1, 18)]))->assertStatus(422)->assertJsonValidationErrors('agenda.1.starts_at');
    }

    /** @return array<string, string> the messages of the form's agenda, by field */
    private function refused($answer): array
    {
        return array_map(fn (array $messages) => $messages[0], $answer->assertStatus(422)->json('errors') ?? $answer->json('response_schema.errors'));
    }

    public function test_an_item_stays_between_the_events_start_and_its_end(): void
    {
        $early = 'The event starts at 10:00 AM. Choose that time or later.';
        $late = 'The event ends at 6:00 PM. Choose that time or earlier.';
        $this->actingAs($this->admin);
        $items = [
            $this->item('Before', $this->at(1, 9, 59), $this->at(1, 11)),
            $this->item('With the start', $this->at(1, 10), $this->at(1, 11)),
            $this->item('Early on another day', $this->at(2, 6), $this->at(2, 7)),
            $this->item('To the end', $this->at(2, 17), $this->at(2, 18)),
            $this->item('Past the end', $this->at(2, 17), $this->at(2, 18, 1)),
            $this->item('From the end', $this->at(2, 18), $this->at(2, 19)),
            $this->item('Another day', $this->at(4, 19), $this->at(4, 20)),
            $this->item('Backwards', $this->at(2, 17), $this->at(2, 16)),
        ];
        $problems = $this->refused($this->postJson('/events/manage', $this->form(['agenda' => $items])));
        $this->assertStringStartsWith('Choose a time on one of the event\'s days', $problems['agenda.6.starts_at']);
        unset($problems['agenda.6.starts_at']);
        $this->assertEquals([
            'agenda.0.starts_at' => $early, 'agenda.4.ends_at' => $late, 'agenda.5.starts_at' => $late, 'agenda.5.ends_at' => $late,
            'agenda.7.ends_at' => 'It must end after it starts.',
        ], $problems);
        $this->assertSame(0, Event::query()->count());
        // An event without an end: only its start.
        $this->assertEquals(['agenda.0.starts_at' => $early], $this->refused($this->postJson('/events/manage', $this->form(['ends_at' => '', 'agenda' => [
            $items[0], $this->item('Late', $this->at(1, 23), $this->at(2, 1)),
        ]]))));

        // In the viewer's format.
        $this->withCredentials()->withUnencryptedCookie(LocalTime::FORMAT_COOKIE, 'dmy-24');
        $this->assertSame('The event starts at 10:00. Choose that time or later.', $this->refused($this->postJson('/events/manage', $this->form(['agenda' => [$items[0]]])))['agenda.0.starts_at']);
    }

    public function test_an_item_nobody_touched_is_not_refused_when_the_events_times_change(): void
    {
        $event = $this->fair();
        $save = function (array $extra, array $lunch = []) use ($event) {
            $data = $this->opened($event);
            $data['agenda'][1] = $lunch + $data['agenda'][1];

            return $this->putJson("/events/manage/{$event->uid}", $this->form($extra + ['agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]));
        };
        // Talk 11:00 and Lunch 1:00 PM lie before the new start.
        $times = ['starts_at' => $this->at(1, 15), 'ends_at' => $this->at(1, 18)];
        $save($times)->assertOk();
        $save($times, ['title' => 'Late lunch'])->assertOk();
        // The new times count, also for an end alone.
        $this->assertSame(['agenda.1.starts_at' => 'The event starts at 3:00 PM. Choose that time or later.'], $this->refused($save($times, ['starts_at' => $this->at(1, 14, 30), 'ends_at' => $this->at(1, 15, 30)])));
        $this->assertSame(['agenda.1.ends_at' => 'The event ends at 5:00 PM. Choose that time or earlier.'], $this->refused($save(['ends_at' => $this->at(1, 17)] + $times, ['ends_at' => $this->at(1, 17, 30)])));
        $save(['starts_at' => $this->at(1, 14)] + $times, ['starts_at' => $this->at(1, 14, 30), 'ends_at' => $this->at(1, 15, 30)])->assertOk();
        $this->assertSame([$this->at(1, 11), $this->at(1, 14, 30)], array_column($this->opened($event)['agenda'], 'starts_at'));
    }

    public function test_the_session_form_keeps_to_the_events_times_too(): void
    {
        $event = $this->fair();
        $add = fn (string $from, string $to) => $this->postJson(self::FOUNDATION."/entity/store/event_agenda_sessions?event={$event->uid}", ['title' => 'Extra', 'starts_at' => $from, 'ends_at' => $to]);
        $late = 'The event ends at 6:00 PM. Choose that time or earlier.';
        $this->assertSame(['starts_at' => 'The event starts at 10:00 AM. Choose that time or later.'], $this->refused($add($this->at(1, 9), $this->at(1, 11))));
        $this->assertSame(['ends_at' => $late], $this->refused($add($this->at(2, 17), $this->at(2, 19))));
        $this->assertSame(['starts_at' => $late], $this->refused($add($this->at(2, 18), '')));
        $this->assertStringStartsWith('Choose a time on one of', $this->refused($add($this->at(4, 19), $this->at(4, 20)))['starts_at']);
        $add($this->at(2, 17), $this->at(2, 18))->assertCreated();

        // One that is outside already: its other fields can change, a new time must fit.
        $lunch = $this->sessionNamed($event, 'Lunch');
        $event->update(['starts_at' => $event->starts_at->copy()->addHours(5)]);
        $change = fn (array $extra) => $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$lunch->uid}", $extra + $this->getJson("/events/manage/sessions/{$lunch->uid}")->json('response_schema.data'));
        $change(['title' => 'Late lunch'])->assertOk();
        $change(['ends_at' => $this->at(1, 14, 30)])->assertOk();
        $this->assertSame(['starts_at' => 'The event starts at 3:00 PM. Choose that time or later.'], $this->refused($change(['starts_at' => $this->at(1, 13, 30)])));
        $this->assertSame(['ends_at' => $late], $this->refused($change(['ends_at' => $this->at(2, 18, 30)])));

        // On the day everything may move past the end.
        $this->putJson("/api/foundation/v1/business-entity/update/event-agenda/{$event->uid}", ['action' => 'reschedule', 'session' => $lunch->uid, 'starts_at' => $this->at(2, 18, 30), 'ends_at' => $this->at(2, 19)])->assertOk();
        $this->assertSame($this->at(2, 18, 30), $this->getJson("/events/manage/sessions/{$lunch->uid}")->json('response_schema.data.starts_at'));
    }

    public function test_a_press_while_the_form_is_being_saved_is_not_undone(): void
    {
        $event = $this->fair();
        $talk = $this->sessionNamed($event, 'Talk');
        $data = $this->opened($event);
        // After the form was checked and before the agenda is locked, somebody presses +10 min.
        DB::connection()->beforeStartingTransaction(function () use ($talk) {
            EventAgendaSession::query()->whereKey($talk->id)->toBase()->update(['ends_at' => $talk->ends_at->copy()->addMinutes(10)]);
        });
        $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => 'Changed', 'agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]))
            ->assertStatus(422)->assertJsonPath('errors.agenda.0', 'The agenda changed meanwhile. Open the event again.');
        $this->assertSame(['Book Fair', $this->at(1, 12, 10)], [$event->fresh()->title, $talk->fresh()->ends_at->format('Y-m-d\TH:i')]);
    }

    public function test_an_old_form_is_refused(): void
    {
        $event = $this->fair();
        $data = $this->opened($event);
        // A colleague adds a session meanwhile.
        $this->postJson(self::FOUNDATION."/entity/store/event_agenda_sessions?event={$event->uid}", ['title' => 'Panel', 'starts_at' => $this->at(2, 11), 'ends_at' => $this->at(2, 12)])->assertCreated();

        $this->putJson("/events/manage/{$event->uid}", $this->form(['agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]))
            ->assertStatus(422)->assertJsonPath('errors.agenda.0', 'The agenda changed meanwhile. Open the event again.');
        $this->assertSame(3, $event->agendaSessions()->count());
    }

    public function test_a_wrong_item_saves_nothing(): void
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $this->form(['agenda' => [
            $this->item('Talk', $this->at(1, 11), $this->at(1, 12)),
            $this->item('Too late', $this->at(5, 11), $this->at(5, 12)),
            $this->item('Backwards', $this->at(1, 15), $this->at(1, 14)),
        ]]))->assertStatus(422)->assertJsonValidationErrors(['agenda.1.starts_at', 'agenda.2.ends_at'])->assertJsonMissingValidationErrors('agenda.0.starts_at');
        $this->assertSame(0, Event::query()->count());

        $this->postJson('/events/manage', $this->form(['agenda' => [$this->item('', $this->at(1, 11), $this->at(1, 12))]]))
            ->assertStatus(422)->assertJsonValidationErrors('agenda.0.title');
        $this->postJson('/events/manage', $this->form(['agenda' => [$this->item('Talk', $this->at(1, 11), '')]]))
            ->assertStatus(422)->assertJsonPath('errors', ['agenda.0.ends_at' => ['When does it end?']]);
        $this->postJson('/events/manage', $this->form(['agenda' => array_fill(0, 61, $this->item('Talk', $this->at(1, 11), $this->at(1, 12)))]))
            ->assertStatus(422)->assertJsonValidationErrors('agenda');

        // Without Agenda ticked, what the hidden step holds is ignored.
        $this->postJson('/events/manage', $this->form(['features' => [], 'agenda' => [$this->item('', '', '')]]))->assertCreated();
        $this->assertSame(0, EventAgendaSession::query()->count());
    }

    public function test_the_agenda_moves_with_the_event(): void
    {
        $event = $this->fair();
        $days = $event->days()->pluck('id')->all();
        $data = $this->opened($event);
        // The date moves by a week; one item gets a new time at once.
        $data['agenda'][1]['starts_at'] = $this->at(9, 13);
        $data['agenda'][1]['ends_at'] = $this->at(9, 14);
        $moved = ['starts_at' => $this->at(8, 10), 'ends_at' => $this->at(9, 18)];
        $this->putJson("/events/manage/{$event->uid}", $this->form($moved + ['agenda_token' => $data['agenda_token'], 'agenda' => $data['agenda']]))->assertOk();

        $this->assertSame($days, $event->days()->pluck('id')->all());
        $rows = $this->opened($event)['agenda'];
        $this->assertSame([$this->at(8, 11), $this->at(9, 13)], array_column($rows, 'starts_at'));
        $this->assertSame([$this->at(8, 12), $this->at(9, 14)], array_column($rows, 'ends_at'));

        // Once a session was started the event can't move; its other details can change.
        $this->sessionNamed($event, 'Talk')->update(['status' => EventAgendaSession::STATUS_ENDED]);
        $this->putJson("/events/manage/{$event->uid}", $this->form())->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $this->putJson("/events/manage/{$event->uid}", $this->form($moved + ['title' => 'Book Fair 2']))->assertOk();
        $this->assertSame($this->at(8, 11), $this->opened($event)['agenda'][0]['starts_at']);
    }
}
