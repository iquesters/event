<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRoom;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\ScheduleForms;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Organisation\Models\Organisation;
use Laravel\Sanctum\Sanctum;

/** What the forms of Days and sessions save and delete, through foundation's API, and what stays closed there. */
class AgendaPageTest extends TestCase
{
    private Organisation $club;

    private $admin;

    private Carbon $first;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EventSeeder::class);
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
        $this->first = now()->addWeek()->startOfDay();
        $this->event = $this->makeEvent($this->club, [
            'title' => 'Book Fair', 'status' => 'published', 'visibility' => 'public', 'feature_schedule' => true,
            'starts_at' => $this->first->copy()->setTime(10, 0), 'ends_at' => $this->first->copy()->addDay()->setTime(18, 0),
        ]);
        app(EventSchedule::class)->syncDays($this->event);
        Activity::query()->delete();
        $this->actingAs($this->admin);
    }

    private function at(int $day, int $hour): string
    {
        return $this->first->copy()->addDays($day - 1)->setTime($hour, 0)->format('Y-m-d\TH:i');
    }

    /** What a form sends when it is saved or deleted, as the form engine does it: to its endpoint, else to its entity's address. */
    private function submit(string $form, string $uid, array $values = [], string $mode = 'edit'): TestResponse
    {
        $schema = ScheduleForms::all()[$form][1];
        $action = $mode === 'view' ? 'delete' : 'update';
        $this->assertTrue($mode === 'edit' || $schema['modes']['view']['allowDelete']);
        [$kind, $name] = str_contains($schema['entity'] ?? '', '/') ? explode('/', $schema['entity']) : ['entity', $schema['entity'] ?? ''];
        $url = $schema['modes'][$mode]['endpoint'] ?? $schema['endpoint'] ?? self::FOUNDATION."/{$kind}/{$action}/{$name}/{uid}";

        return $this->json($mode === 'view' ? 'DELETE' : ($schema['modes']['edit']['method'] ?? $schema['method']), str_replace('{uid}', $uid, $url), $values);
    }

    private function added(array $values = []): EventAgendaSession
    {
        $this->submit(ScheduleForms::SESSION_ADD, $this->event->uid, $values + ['title' => 'Workshop', 'starts_at' => $this->at(1, 11), 'ends_at' => $this->at(1, 12)])->assertCreated();

        return EventAgendaSession::query()->latest('id')->firstOrFail();
    }

    private function openedSession(EventAgendaSession $session): array
    {
        return $this->getJson(str_replace('{uid}', $session->uid, ScheduleForms::session(false)['dataEndpoint']))->assertOk()->json('response_schema.data');
    }

    private function reserve(EventAgendaSession $session, int $guests = 0): EventRegistration
    {
        $registration = $this->event->registrations()->create(['user_id' => $this->memberOf($this->club)->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => $guests]);
        app(EventSchedule::class)->reserve($registration, $session, 1 + $guests);

        return $registration;
    }

    /** @return array<string, array<string, string>> action => its details, of everything written since the last call */
    private function log(): array
    {
        $log = Activity::query()->with('metas')->orderBy('id')->get()->mapWithKeys(fn (Activity $entry) => [
            $entry->action => $entry->metas->pluck('meta_value', 'meta_key')->except(['ip', 'device'])->all() + ['record' => $entry->record_uid, 'organisation' => (int) $entry->organisation_id, 'by' => (int) $entry->user_id],
        ])->all();
        Activity::query()->delete();

        return $log;
    }

    private function entry(string $uid, array $details = []): array
    {
        return $details + ['record' => $uid, 'organisation' => (int) $this->club->id, 'by' => (int) $this->admin->id];
    }

    public function test_every_form_saves_with_its_own_message_and_entry_in_the_log(): void
    {
        // The setting.
        $this->submit(ScheduleForms::SETTINGS, $this->event->uid, ['ask_days' => true])->assertOk()->assertJsonPath('message', 'People will be asked which days they come.');
        $this->assertTrue($this->event->fresh()->ask_days);
        $this->assertEquals(['event.event_changed' => $this->entry($this->event->uid, ['old.ask_days' => 'No', 'new.ask_days' => 'Yes'])], $this->log());
        $this->submit(ScheduleForms::SETTINGS, $this->event->uid, ['ask_days' => true])->assertOk();
        $this->assertSame([], $this->log());
        $this->submit(ScheduleForms::SETTINGS, $this->event->uid, ['ask_days' => false])->assertOk()->assertJsonPath('message', 'Saved.');
        $this->log();

        // A day.
        $day = $this->event->days()->first();
        $this->submit(ScheduleForms::DAY, $day->uid, ['label' => 'Opening day', 'starts_at' => '', 'ends_at' => '', 'capacity' => '200'])
            ->assertOk()->assertJsonPath('message', 'Day saved.')->assertJsonPath('response_schema.data.label', 'Opening day')->assertJsonPath('response_schema.data.capacity', 200);
        $this->assertEquals(['event.day_changed' => $this->entry($day->uid, ['old.label' => 'Day 1', 'new.label' => 'Opening day', 'old.capacity' => null, 'new.capacity' => '200'])],
            array_map(fn (array $details) => $details + ['old.capacity' => null], $this->log()));

        // A room: added, changed, deleted.
        $this->submit(ScheduleForms::ROOM_ADD, $this->event->uid, ['name' => ' Hall A ', 'capacity' => '', 'note' => ''])
            ->assertCreated()->assertJsonPath('message', 'Hall A added.')->assertJsonPath('response_schema.data.redirect_url', 'reload');
        $room = $this->event->rooms()->sole();
        $this->assertSame(['Hall A', null, null, 1, (int) $this->event->id], [$room->name, $room->capacity, $room->note, $room->sort, (int) $room->event_id]);
        $this->submit(ScheduleForms::ROOM, $room->uid, ['name' => 'Hall B', 'capacity' => 40, 'note' => 'First floor'])
            ->assertOk()->assertJsonPath('message', 'Room saved.')->assertJsonPath('response_schema.data.capacity_label', '40');
        $log = $this->log();
        $this->assertSame(['event.room_created', 'event.room_changed'], array_keys($log));
        $this->assertSame(['Hall A', 'Hall B', '40', 'note'], [$log['event.room_changed']['old.name'], $log['event.room_changed']['new.name'], $log['event.room_changed']['new.capacity'], $log['event.room_changed']['also_changed']]);

        // A session: added, changed, deleted.
        $this->submit(ScheduleForms::SESSION_ADD, $this->event->uid, ['title' => 'Talk', 'starts_at' => $this->at(2, 11), 'room' => $room->uid, 'speakers' => 'Asha Roy, Dev Sen', 'is_fixed' => true])
            ->assertCreated()->assertJsonPath('message', 'Talk added.')->assertJsonPath('response_schema.data.redirect_url', 'reload');
        $talk = $this->event->agendaSessions()->sole();
        $this->assertSame([$room->id, 'planned', true, "Asha Roy\nDev Sen", (int) $this->admin->id], [$talk->room_id, $talk->status, $talk->is_fixed, $talk->speakers, (int) $talk->created_by]);
        $this->submit(ScheduleForms::SESSION, $talk->uid, ['title' => 'Asha talks', 'capacity' => 10] + $this->openedSession($talk))
            ->assertOk()->assertJsonPath('message', 'Session saved.')->assertJsonPath('response_schema.data.title', 'Asha talks');
        $log = $this->log();
        $this->assertSame(['event.agenda_session_created', 'event.agenda_session_changed'], array_keys($log));
        $this->assertSame([$this->event->uid, '10', 'title'], [$log['event.agenda_session_changed']['event'], $log['event.agenda_session_changed']['new.capacity'], $log['event.agenda_session_changed']['also_changed']]);
        $this->assertStringNotContainsString('Asha', json_encode($log));

        $this->submit(ScheduleForms::ROOM, $room->uid, mode: 'view')->assertOk()->assertJsonPath('message', 'Room deleted. Its sessions have no room now.');
        $this->assertSame([0, null], [$this->event->rooms()->count(), $talk->fresh()->room_id]);
        $this->submit(ScheduleForms::SESSION, $talk->uid, mode: 'view')->assertOk()->assertJsonPath('message', 'Session deleted.');
        $this->assertSame(0, $this->event->agendaSessions()->count());
        $this->assertEquals(['event.room_deleted' => $this->entry($room->uid), 'event.agenda_session_deleted' => $this->entry($talk->uid, ['event' => $this->event->uid])], $this->log());
    }

    public function test_a_new_time_is_a_new_plan_and_no_limit_gives_the_seats_back(): void
    {
        $session = $this->added(['capacity' => 5]);
        $session->setMeta(EventAgendaSession::META_PLANNED_STARTS_AT, $session->starts_at->copy()->subMinutes(10));
        $this->reserve($session, guests: 1);

        // Another title changes neither.
        $this->submit(ScheduleForms::SESSION, $session->uid, ['title' => 'Bookbinding'] + $this->openedSession($session))->assertOk();
        $this->assertNotNull($session->fresh()->plannedStart());
        $this->assertSame(2, app(EventSchedule::class)->reservedSeats($session));

        $this->submit(ScheduleForms::SESSION, $session->uid, ['capacity' => 1] + $this->openedSession($session))->assertStatus(422)
            ->assertJsonPath('response_schema.errors.capacity.0', '2 seats are reserved already: the limit can\'t be lower.');
        $this->log();
        $this->submit(ScheduleForms::SESSION, $session->uid, ['capacity' => '', 'starts_at' => $this->at(1, 10)] + $this->openedSession($session))->assertOk();
        $this->assertSame([null, null, 0], [$session->fresh()->capacity, $session->fresh()->plannedStart(), $session->reservations()->count()]);
        $this->assertSame('1', $this->log()['event.agenda_session_changed']['reservations_removed']);
    }

    public function test_a_session_that_was_started_or_has_reserved_seats_is_not_deleted(): void
    {
        $session = $this->added(['capacity' => 5]);
        $registration = $this->reserve($session);
        $this->log();
        $delete = fn () => $this->submit(ScheduleForms::SESSION, $session->uid, mode: 'view');
        $delete()->assertStatus(409)->assertJsonPath('message', 'People reserved seats at Workshop, so it can\'t be deleted. Cancel it instead.');

        app(EventSchedule::class)->cancelReservation($registration, $session);
        $session->update(['status' => EventAgendaSession::STATUS_LIVE]);
        $session->setMeta(EventAgendaSession::META_STARTED_AT, now());
        $delete()->assertStatus(409)->assertJsonPath('message', 'Workshop has been started, so it can\'t be deleted. Cancel it instead.');
        $this->assertNotNull($session->fresh());
        $this->assertSame([], $this->log());
    }

    public function test_only_who_manages_the_event_and_only_what_the_page_saves(): void
    {
        $room = EventRoom::create(['event_id' => $this->event->id, 'name' => 'Hall A']);
        $session = $this->added(['capacity' => 5]);
        $day = $this->event->days()->first();
        $reservation = $this->reserve($session);
        $values = $this->openedSession($session);
        $saves = [
            fn () => $this->submit(ScheduleForms::SETTINGS, $this->event->uid, ['ask_days' => true]),
            fn () => $this->submit(ScheduleForms::DAY, $day->uid, ['label' => 'Theirs']),
            fn () => $this->submit(ScheduleForms::ROOM_ADD, $this->event->uid, ['name' => 'Theirs']),
            fn () => $this->submit(ScheduleForms::ROOM, $room->uid, ['name' => 'Theirs']),
            fn () => $this->submit(ScheduleForms::ROOM, $room->uid, mode: 'view'),
            fn () => $this->submit(ScheduleForms::SESSION_ADD, $this->event->uid, ['title' => 'Theirs', 'starts_at' => $this->at(1, 14)]),
            fn () => $this->submit(ScheduleForms::SESSION, $session->uid, ['title' => 'Theirs'] + $values),
            fn () => $this->submit(ScheduleForms::SESSION, $session->uid, mode: 'view'),
        ];
        foreach ([$this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Beta Club'), 'admin')] as $other) {
            $this->actingAs($other);
            array_map(fn (\Closure $save) => $save()->assertNotFound(), $saves);
        }
        $this->actingAs($this->admin);
        $this->event->update(['feature_schedule' => false]);
        array_map(fn (\Closure $save) => $save()->assertNotFound(), $saves);
        $this->event->update(['feature_schedule' => true]);

        // The tables stay closed for everything else, also for who manages the event.
        $api = self::FOUNDATION;
        $this->putJson("{$api}/entity/update/events/{$this->event->uid}", ['title' => 'Mine'])->assertNotFound();
        $this->deleteJson("{$api}/entity/delete/events/{$this->event->uid}")->assertNotFound();
        $this->postJson("{$api}/entity/store/event_days", ['event_id' => $this->event->id, 'label' => 'Day 9', 'date' => '2027-01-09'])->assertNotFound();
        $this->deleteJson("{$api}/entity/delete/event_days/{$day->uid}")->assertNotFound();
        $this->postJson("{$api}/entity/store/event_rooms", ['event_id' => $this->event->id, 'name' => 'Hall'])->assertNotFound();
        $this->postJson("{$api}/entity/store/event_rooms?event[]={$this->event->uid}", ['name' => 'Hall'])->assertNotFound();
        $this->putJson("{$api}/entity/update/event_agenda_sessions/{$session->uid}", ['title' => 'Mine'])->assertNotFound();
        $this->deleteJson("{$api}/entity/delete/event_agenda_sessions/{$session->uid}")->assertNotFound();
        $this->postJson("{$api}/business-entity/store/event-agenda-session", ['session__title' => 'Mine'])->assertNotFound();
        $this->getJson("{$api}/business-entity/show/event-agenda-session/{$session->uid}")->assertForbidden();
        $this->deleteJson("{$api}/entity/delete/event_agenda_session_reservations/{$session->reservations()->sole()->id}")->assertForbidden();

        // More than the form has isn't saved.
        $other = $this->makeEvent($this->club, ['feature_schedule' => true]);
        $this->submit(ScheduleForms::SETTINGS, $this->event->uid, ['ask_days' => true, 'title' => 'Mine'])->assertOk();
        $this->submit(ScheduleForms::ROOM, $room->uid, ['name' => 'Hall B', 'event_id' => $other->id, 'sort' => 9])->assertOk();
        $this->submit(ScheduleForms::SESSION, $session->uid, ['title' => 'Talk', 'status' => 'cancelled', 'session__status' => 'cancelled', 'event_id' => $other->id, 'reservations' => [['id' => 1, 'remove' => true]]] + $this->openedSession($session))->assertOk();
        $this->assertSame(['Book Fair', $this->event->id, $this->event->id, 'planned', 1], [$this->event->fresh()->title, $room->fresh()->event_id, $session->fresh()->event_id, $session->fresh()->status, $session->reservations()->count()]);
        $this->assertSame($reservation->id, $session->reservations()->sole()->registration_id);

        // Nothing is saved at the page's own addresses any more.
        $own = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_contains($route->getActionName(), 'EventScheduleController'));
        $this->assertNotEmpty($own);
        $this->assertSame([['GET', 'HEAD']], $own->map->methods()->unique()->values()->all());
    }

    public function test_adding_a_session_changes_one_table(): void
    {
        $written = [];
        DB::listen(function ($query) use (&$written) {
            if (preg_match('/^(?:insert into|update|delete from) `(event\w*)`/', $query->sql, $table)) {
                $written[] = $table[1];
            }
        });
        $session = $this->added();
        $this->assertSame(['event_agenda_sessions'], $written);
        $this->assertSame(EventDay::query()->where('event_id', $this->event->id)->orderBy('date')->value('id'), $session->day_id);
    }

    public function test_a_cancelled_sessions_link_to_join_is_not_given_out(): void
    {
        $session = $this->added(['capacity' => 5, 'online_url' => 'https://example.test/join']);
        $registration = $this->reserve($session);
        auth()->forgetGuards();
        Sanctum::actingAs($registration->user);
        $links = function () {
            $page = $this->getJson("/api/event/v1/public/events/{$this->event->uid}")->assertOk()->json('response_schema.data.schedule.days.0.sessions.0');
            $mine = app(EventSchedule::class)->mySchedule($this->event->registrations()->sole())[0];

            return [$page['online_url'], $page['has_online'], $mine['online_url'], $page['status']];
        };
        $this->assertSame(['https://example.test/join', true, 'https://example.test/join', 'planned'], $links());
        $session->update(['status' => EventAgendaSession::STATUS_CANCELLED]);
        $this->assertSame([null, true, null, 'cancelled'], $links());
    }
}
