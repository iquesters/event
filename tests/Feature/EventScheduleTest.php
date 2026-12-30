<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventDay;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;
use Laravel\Sanctum\Sanctum;

/**
 * Days and sessions (the Schedule pack): one day per date of the event, rooms and
 * sessions on those days, seats reserved at limited sessions, the days people come
 * (when the event asks), and check-in per day and at a session's door.
 */
class EventScheduleTest extends TestCase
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

    /** A free three-day festival with the Schedule pack: 10:00 on the first day to 18:00 on the third. */
    private function festival(array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Book Fair', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => $this->first->copy()->setTime(10, 0)->format('Y-m-d\TH:i'),
            'ends_at' => $this->first->copy()->addDays(2)->setTime(18, 0)->format('Y-m-d\TH:i'),
            'venue' => 'Town Hall', 'registration_open' => true, 'features' => ['schedule'],
        ])->assertCreated();
        auth()->forgetGuards();

        return Event::query()->latest('id')->firstOrFail();
    }

    private function at(int $day, int $hour): string
    {
        return $this->first->copy()->addDays($day - 1)->setTime($hour, 0)->format('Y-m-d\TH:i');
    }

    /** @return list<EventDay> */
    private function days(Event $event): array
    {
        return $event->days()->get()->all();
    }

    private function addSession(Event $event, array $values): EventAgendaSession
    {
        $this->actingAs($this->admin)->postJson(self::FOUNDATION."/entity/store/event_agenda_sessions?event={$event->uid}", $values)->assertCreated();
        auth()->forgetGuards();

        return EventAgendaSession::query()->latest('id')->firstOrFail();
    }

    private function pass(Event $event, int $guests = 0, ?array $days = null): EventRegistration
    {
        $registration = $event->registrations()->create([
            'user_id' => $this->memberOf($this->club)->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => $guests,
        ]);
        $registration->saveDays($days);

        return $registration->setRelation('event', $event);
    }

    public function test_the_event_gets_a_day_for_each_date_and_keeps_them_in_step(): void
    {
        $event = $this->festival();
        $this->assertSame(['Day 1', 'Day 2', 'Day 3'], $event->days()->pluck('label')->all());

        $this->actingAs($this->admin)->get("/events/manage/{$event->uid}/links")->assertOk()->assertSee('Days and sessions');
        $this->get("/events/manage/{$event->uid}/schedule")->assertOk()->assertSee('Add a session');
        $this->getJson("/events/manage/{$event->uid}/schedule/days")->assertOk();

        // A day's own name, hours and limit.
        [$one] = $this->days($event);
        $this->putJson(self::FOUNDATION."/entity/update/event_days/{$one->uid}", ['label' => 'Opening day', 'starts_at' => $this->at(1, 9), 'ends_at' => $this->at(1, 8)])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at', 'response_schema.errors');
        $this->putJson(self::FOUNDATION."/entity/update/event_days/{$one->uid}", ['label' => 'Opening day', 'capacity' => 200])->assertOk();

        // Shorter: the last day goes (it had nothing on it); a named day keeps its name.
        $event->update(['ends_at' => $this->first->copy()->addDay()->setTime(18, 0)]);
        app(EventSchedule::class)->syncDays($event);
        $this->assertSame(['Opening day', 'Day 2'], $event->days()->pluck('label')->all());

        // Without the pack: no schedule pages.
        $plain = $this->makeEvent($this->club);
        $this->get("/events/manage/{$plain->uid}/schedule")->assertNotFound();
    }

    public function test_sessions_fall_on_a_day_and_limited_ones_take_reserved_seats(): void
    {
        $event = $this->festival();
        [, $two] = $this->days($event);

        $this->actingAs($this->admin)->postJson(self::FOUNDATION."/entity/store/event_rooms?event={$event->uid}", ['name' => 'Hall B', 'capacity' => 40])->assertCreated();
        $room = $event->rooms()->sole();

        // Outside the event's days: refused.
        $this->postJson(self::FOUNDATION."/entity/store/event_agenda_sessions?event={$event->uid}", ['title' => 'Too late', 'starts_at' => $this->at(5, 11)])
            ->assertStatus(422)->assertJsonValidationErrors('starts_at', 'response_schema.errors');
        auth()->forgetGuards();

        $workshop = $this->addSession($event, [
            'title' => 'Bookbinding workshop', 'starts_at' => $this->at(2, 11), 'ends_at' => $this->at(2, 12),
            'room' => $room->uid, 'capacity' => 2, 'speakers' => "Asha Rao, Dev Sen",
        ]);
        $talk = $this->addSession($event, ['title' => 'Keynote', 'starts_at' => $this->at(1, 10)]);
        $this->assertSame($two->id, $workshop->day_id);
        $this->assertSame(['Asha Rao', 'Dev Sen'], $workshop->speakerNames());

        $ann = $this->pass($event, guests: 1);
        $ben = $this->pass($event);
        $waiting = $event->registrations()->create(['user_id' => $this->memberOf($this->club)->id, 'status' => EventRegistration::STATUS_AWAITING_PAYMENT]);

        // Ann takes both seats; Ben finds it full.
        $this->actingAs($ann->user)->postJson("/events/sessions/{$workshop->uid}/reserve", ['seats' => 2])->assertOk();
        $this->actingAs($ben->user)->postJson("/events/sessions/{$workshop->uid}/reserve")->assertStatus(422)->assertJsonPath('message', 'This session is full.');
        // An open session needs no seat; an unconfirmed pass can't reserve.
        $this->postJson("/events/sessions/{$talk->uid}/reserve")->assertStatus(422);
        $this->actingAs($waiting->user)->postJson("/events/sessions/{$workshop->uid}/reserve")->assertStatus(422);

        // Ann gives hers back; Ben gets one.
        $this->actingAs($ann->user)->deleteJson("/events/sessions/{$workshop->uid}/reserve")->assertOk();
        $this->actingAs($ben->user)->postJson("/events/sessions/{$workshop->uid}/reserve")->assertOk();
        $this->assertSame(1, app(EventSchedule::class)->reservedSeats($workshop));

        // The limit can't go below what is reserved.
        auth()->forgetGuards();
        $this->actingAs($this->admin)->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$workshop->uid}", [
            'title' => 'Bookbinding workshop', 'starts_at' => $this->at(2, 11), 'capacity' => 0,
        ])->assertStatus(422);

        // The app: the schedule by day, with what Ben holds; Ben reserves and cancels through the API.
        auth()->forgetGuards();
        Sanctum::actingAs($ben->user);
        $data = $this->getJson("/api/event/v1/public/events/{$event->uid}")->assertOk()->json('response_schema.data.schedule');
        $this->assertSame(['Day 1', 'Day 2', 'Day 3'], array_column($data['days'], 'label'));
        $card = collect($data['days'][1]['sessions'])->firstWhere('uid', $workshop->uid);
        $this->assertSame(1, $card['reserved']);
        $this->assertSame(1, $card['seats_left']);
        $this->assertSame('Hall B', $card['room']['name']);

        $this->postJson("/api/event/v1/me/events/{$event->uid}/sessions/{$workshop->uid}/cancel")->assertOk();
        $this->assertSame(0, app(EventSchedule::class)->reservedSeats($workshop));
        $this->postJson("/api/event/v1/me/events/{$event->uid}/sessions/{$workshop->uid}/reserve", ['seats' => 1])->assertOk()
            ->assertJsonPath('response_schema.data.my_schedule.0.uid', $workshop->uid);

        // Cancelling the registration gives the seats back.
        $ben->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->assertSame(0, app(EventSchedule::class)->reservedSeats($workshop));
    }

    public function test_people_choose_their_days_when_the_event_asks_and_full_days_are_closed(): void
    {
        $event = $this->festival();
        [$one, $two, $three] = $this->days($event);
        $this->actingAs($this->admin)->putJson(self::FOUNDATION."/entity/update/events/{$event->uid}", ['ask_days' => true])->assertOk();
        $this->putJson(self::FOUNDATION."/entity/update/event_days/{$one->uid}", ['label' => 'Day 1', 'capacity' => 2])->assertOk();
        auth()->forgetGuards();

        // The form asks which days, with the places left.
        $form = \Iquesters\Event\Support\EventForms::registration($event->fresh());
        $field = collect($form['fields'])->firstWhere('id', 'days');
        $this->assertSame([$one->uid, $two->uid, $three->uid], array_column($field['options'], 'value'));

        $ann = $this->memberOf($this->club);
        $this->actingAs($ann)->postJson("/events/{$event->uid}/register", ['guests' => 1, 'days' => [$one->uid]])->assertOk();
        $this->assertSame([$one->id], array_map('intval', EventRegistration::query()->where('user_id', $ann->id)->sole()->dayIds()));

        $ben = $this->memberOf($this->club);
        $this->actingAs($ben)->postJson("/events/{$event->uid}/register", ['days' => []])->assertStatus(422)->assertJsonValidationErrors('days');
        $this->postJson("/events/{$event->uid}/register", ['days' => [$one->uid]])->assertStatus(422)->assertJsonValidationErrors('days');
        $this->postJson("/events/{$event->uid}/register", ['days' => [$two->uid, $three->uid]])->assertOk();

        // Ann moves to the second day: the first has room again.
        $this->actingAs($ann)->putJson("/events/{$event->uid}/days", ['days' => [$two->uid]])->assertOk();
        $this->assertSame(0, app(EventSchedule::class)->dayCounts($event)[$one->id]);
        $this->assertSame(3, app(EventSchedule::class)->dayCounts($event)[$two->id]);

        // The organisers' list says which days.
        $csv = $this->actingAs($this->admin)->get("/events/manage/{$event->uid}/attendees.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString(',Days', $csv);
        $this->assertStringContainsString('"Day 2, Day 3"', $csv);
    }

    public function test_the_doors_counts_take_the_same_queries_for_any_number_of_people(): void
    {
        $event = $this->festival();
        [$one, $two] = $this->days($event);
        $queries = function () use ($event, $one): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $counts = app(EventSchedule::class)->doorCountsForDay($event->fresh(), $one);
            DB::disableQueryLog();

            return [$counts['expected'], count(DB::getQueryLog())];
        };
        $this->pass($event, guests: 1, days: [$one->id]);
        $queries(); // the status lists, read once
        [$expected, $few] = $queries();
        $this->assertSame(2, $expected);

        $this->pass($event, days: [$one->id]);
        $this->pass($event, days: [$two->id]);
        $this->pass($event);
        $this->assertSame([4, $few], $queries());
    }

    public function test_the_door_checks_in_once_per_day_and_at_a_sessions_own_door(): void
    {
        $event = $this->festival();
        [$one, $two] = $this->days($event);
        $workshop = $this->addSession($event, ['title' => 'Workshop', 'starts_at' => $this->at(2, 11), 'capacity' => 5]);
        $ann = $this->pass($event, guests: 1, days: [$one->id]);
        $ben = $this->pass($event);
        app(EventSchedule::class)->reserve($ann, $workshop, 2);

        $this->travelTo($this->first->copy()->setTime(9, 30));
        $this->actingAs($this->admin);
        $this->get("/events/manage/{$event->uid}/check-in")->assertOk()
            ->assertSeeInOrder(['id="scan-place"', 'Entrance', 'Today', 'Change', '?at=day:'.$one->uid.'"', 'aria-current="true"', 'Today', '?at=day:'.$two->uid.'"', 'Day 2 · ', '?at=session:'.$workshop->uid.'"', 'Workshop'], false)
            ->assertSee('const at = "day:'.$one->uid.'"', false);
        // At the workshop's own door, on its day.
        $this->travelTo($this->first->copy()->addDay()->setTime(10, 30));
        $this->get("/events/manage/{$event->uid}/check-in?at=session:{$workshop->uid}")->assertOk()
            ->assertSeeInOrder(['id="scan-place"', 'Workshop', 'Today, 11:00 AM', 'Change'], false)->assertSee('const at = "session:'.$workshop->uid.'"', false);
        $this->travelTo($this->first->copy()->setTime(9, 30));

        $url = "/events/manage/{$event->uid}/check-in";
        $look = fn (EventRegistration $pass, string $at) => $this->postJson($url, ['code' => $pass->uid, 'at' => $at]);
        [$dayOne, $dayTwo, $door] = ['day:'.$one->uid, 'day:'.$two->uid, 'session:'.$workshop->uid];
        $look($ann, $dayOne)->assertOk()->assertJsonPath('response_schema.data.note', null)->assertJsonPath('response_schema.data.counts', ['checked_in' => 0, 'expected' => 3]);
        $this->checkIn($ann, 0, ['at' => $dayOne])->assertOk();
        $this->checkIn($ann, 1, ['at' => $dayOne])->assertOk()->assertJsonPath('response_schema.data.counts', ['checked_in' => 2, 'expected' => 3]);
        $this->checkIn($ann, 1, ['at' => $dayOne])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'already');
        $this->assertNotNull($ann->fresh()->checked_in_at);

        // Saving the day keeps "Checked in" in its row.
        $this->putJson(self::FOUNDATION."/entity/update/event_days/{$one->uid}", ['label' => $one->label])->assertOk()->assertJsonPath('response_schema.data.checked_in_label', '2');

        // The next day is a new check-in; Ann didn't choose it, so the door is told.
        $look($ann, $dayTwo)->assertOk()->assertJsonPath('response_schema.data.people.0.done', null)->assertJsonPath('response_schema.data.note', 'They did not choose Day 2 (they chose Day 1).');
        $this->checkIn($ann, 0, ['at' => $dayTwo])->assertOk();
        // At the event as a whole, someone who came on two days is one.
        $this->assertSame(['checked_in' => 2, 'expected' => 3], app(EventSchedule::class)->doorCounts($event));

        // The session's door: only those with seats, and as many as they have.
        $look($ben, $door)->assertStatus(422)->assertJsonPath('response_schema.errors.code', 'no_seat');
        $this->checkIn($ben, 0, ['at' => $door])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'no_seat');
        $look($ann, $door)->assertOk()->assertJsonPath('response_schema.data.note', '2 seats at this session.');
        $this->checkIn($ann, 0, ['at' => $door])->assertOk()->assertJsonPath('response_schema.data.counts', ['checked_in' => 1, 'expected' => 2]);
        $workshop->reservations()->where('registration_id', $ann->id)->update(['seats' => 1]);
        $look($ann, $door)->assertJsonPath('response_schema.data.people.1.none', 'No seat here');
        $this->checkIn($ann, 1, ['at' => $door])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'no_seat');
        $this->checkIn($ann, 0, ['at' => $door, 'undo' => true])->assertOk()->assertJsonPath('response_schema.data.counts.checked_in', 0);

        // Undo is per place.
        $this->checkIn($ann, 0, ['at' => $dayOne, 'undo' => true])->assertOk()->assertJsonPath('response_schema.data.counts.checked_in', 1);
        $this->checkIn($ann, 1, ['at' => $dayOne, 'undo' => true])->assertOk()->assertJsonPath('response_schema.data.counts.checked_in', 0);
        $this->assertNotNull($ann->fresh()->checked_in_at); // still in on Day 2
        $this->checkIn($ann, 0, ['at' => $dayTwo, 'undo' => true])->assertOk();
        $this->assertNull($ann->fresh()->checked_in_at);

        // A door still set to a session that was cancelled: nobody is let in there any more.
        $gone = 'This door\'s place has changed or gone: reload the page and choose where you check people in.';
        $workshop->update(['status' => EventAgendaSession::STATUS_CANCELLED]);
        $look($ann, $door)->assertStatus(422)->assertJsonPath('response_schema.errors.code', 'stale_place')->assertJsonPath('message', $gone);
        $this->checkIn($ann, 0, ['at' => $door])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'stale_place');
        $this->assertNull($ann->fresh()->checked_in_at);
        // Gone altogether: refused too, never a check-in for the whole event.
        $workshop->delete();
        $look($ben, $door)->assertStatus(422)->assertJsonPath('response_schema.errors.code', 'stale_place')->assertJsonPath('message', $gone);
        $this->checkIn($ben, 0, ['at' => $door])->assertStatus(409)->assertJsonPath('response_schema.errors.code', 'stale_place')->assertJsonPath('message', $gone);
        $this->assertNull($ben->fresh()->checked_in_at);
        // One day and no such session: nothing to choose, and the page still checks in on that day.
        $single = $this->festival(['title' => 'One day', 'ends_at' => $this->first->copy()->setTime(18, 0)->format('Y-m-d\TH:i')]);
        $this->actingAs($this->admin)->get("/events/manage/{$single->uid}/check-in")->assertOk()
            ->assertDontSee('scan-place', false)->assertSee('const at = "day:'.$this->days($single)[0]->uid.'"', false);

        // The page itself picks a place that is there.
        $this->get($url.'?at=session:'.$workshop->uid)->assertOk();
    }
}
