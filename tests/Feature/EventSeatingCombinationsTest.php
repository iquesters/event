<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Support\Seat;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/**
 * Seating with the event's other choices: a free event, people attending in person or online,
 * rows and tables in one hall, rows numbered 1, 2, 3, passes for any seat next to reserved
 * seats, and an event of several days.
 */
class EventSeatingCombinationsTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    /** Stalls: rows A and B with 4 seats, an aisle after seat 2, A1 kept back. Lawn: 3 people, no numbers. */
    private function venue(): EventVenue
    {
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Town Hall', 'city' => 'Kolkata', 'status' => 'active',
            'zones' => [
                ['name' => 'Stalls', 'gate' => 'Gate 1', 'kind' => 'numbered', 'rows' => 'A-B: 4', 'aisles' => '2', 'blocked' => 'A1'],
                ['name' => 'Lawn', 'gate' => 'Gate 2', 'kind' => 'open', 'capacity' => 3],
            ],
        ])->assertCreated();
        auth()->forgetGuards();

        return EventVenue::query()->with('zones')->where('name', 'Town Hall')->sole();
    }

    private function newEvent(array $values): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $values + [
            'organisation_id' => $this->club->id, 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true,
        ])->assertCreated();
        auth()->forgetGuards();

        return Event::query()->where('title', $values['title'])->sole();
    }

    private function person(array $extra = []): array
    {
        return $extra + ['name' => 'Guest', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg'];
    }

    private function people(array $guests, array $extra = []): array
    {
        return $extra + ['name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true, 'guests' => $guests];
    }

    private function data($response): array
    {
        return $response->json('response_schema.data') ?? $response->json('data');
    }

    /** @return list<string> the seat each person of the registration has, in order */
    private function seatsOf(EventRegistration $registration): array
    {
        return EventPlace::query()->with('zone')->where('registration_id', $registration->id)->orderBy('person')->get()
            ->map(fn (EventPlace $p) => $p->seat()->label())->all();
    }

    private function api(string $uid, string $what): string
    {
        return "/api/event/v1/me/events/{$uid}/{$what}";
    }

    public function test_a_free_event_with_seating_gives_everyone_coming_a_seat(): void
    {
        $venue = $this->venue();
        [$stalls] = [$venue->zones[0]->uid];
        $event = $this->newEvent(['title' => 'Open Mic', 'is_paid' => false, 'features' => ['venue'], 'venue_id' => $venue->id]);

        // The app and the website get the free form with seating on.
        $rahul = $this->makeUser();
        $form = $this->data($this->actingAs($rahul, 'sanctum')->getJson($this->api($event->uid, 'registration'))->assertOk());
        $this->assertSame(['free', true], [$form['kind'], $form['seating']]);
        $this->assertSame([2], $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats')->assertOk())['zones'][0]['aisles']);

        // Rahul and two guests choose three seats: each person has one.
        $this->postJson($this->api($event->uid, 'register'), ['guests' => 2, 'seats' => ["{$stalls}/A/2", "{$stalls}/A/3", "{$stalls}/A/4"]])->assertOk();
        $registration = EventRegistration::query()->where('user_id', $rahul->id)->sole();
        $this->assertSame(['Stalls A2', 'Stalls A3', 'Stalls A4'], $this->seatsOf($registration));

        // Priya: a seat taken, a seat short, then the best seats left when she chooses none.
        $priya = $this->makeUser();
        $this->actingAs($priya, 'sanctum')->postJson($this->api($event->uid, 'register'), ['guests' => 1, 'seats' => ["{$stalls}/A/3", "{$stalls}/B/1"]])->assertStatus(422);
        $this->postJson($this->api($event->uid, 'register'), ['guests' => 1, 'seats' => ["{$stalls}/B/1"]])
            ->assertStatus(422)->assertJsonPath('message', 'Choose 2 seats: one for each person coming.');
        $this->postJson($this->api($event->uid, 'register'), ['guests' => 1])->assertOk();
        $this->assertSame(['Stalls B1', 'Stalls B2'], $this->seatsOf(EventRegistration::query()->where('user_id', $priya->id)->sole()));

        // The event's own page (no seat map there): the best seat left, then the lawn.
        $dev = $this->memberOf($this->club);
        $this->actingAs($dev)->postJson("/events/{$event->uid}/register", ['guests' => 0])->assertOk();
        $this->assertSame(['Stalls B3'], $this->seatsOf(EventRegistration::query()->where('user_id', $dev->id)->sole()));

        // Cancelled: Rahul's seats are free again.
        $this->actingAs($rahul)->deleteJson("/events/{$event->uid}/register")->assertOk();
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
    }

    public function test_people_coming_in_person_get_seats_and_people_joining_online_none(): void
    {
        $venue = $this->venue();
        $stalls = $venue->zones[0]->uid;
        $event = $this->newEvent([
            'title' => 'Hybrid Talk', 'is_paid' => true, 'location_type' => Event::LOCATION_HYBRID, 'online_url' => 'https://meet.example.test/talk',
            'features' => ['venue'], 'venue_id' => $venue->id,
            'tickets' => [
                ['name' => 'Stalls', 'price' => 800, 'for' => 'everyone', 'attend' => 'in_person', 'zone' => $stalls],
                ['name' => 'Online', 'price' => 200, 'for' => 'everyone', 'attend' => 'online'],
            ],
        ]);

        // The form asks how each person attends (so the seats are chosen on the one page).
        $rahul = $this->makeUser();
        $form = $this->data($this->actingAs($rahul, 'sanctum')->getJson($this->api($event->uid, 'registration'))->assertOk());
        $this->assertTrue($form['seating']);
        $this->assertContains('attend_mode', array_column($form['form']['fields'], 'id'));

        // Rahul comes in person, his guest joins online: one seat, for Rahul.
        $body = $this->people([$this->person(['name' => 'Asha', 'attend_mode' => 'online'])], ['attend_mode' => 'in_person', 'seats' => ["{$stalls}/A/3"]]);
        $this->assertSame(800 + 200, (int) $this->data($this->postJson($this->api($event->uid, 'quote'), $body))['total']);
        $this->postJson($this->api($event->uid, 'register'), [...$body, 'seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]])
            ->assertStatus(422)->assertJsonPath('message', 'Choose one seat.');
        $this->postJson($this->api($event->uid, 'register'), $body)->assertOk();
        $registration = EventRegistration::query()->where('user_id', $rahul->id)->sole();
        $this->assertSame(['Stalls A3'], $this->seatsOf($registration));
        $people = array_values($registration->peopleList());
        $this->assertSame(['Stalls A3', null], [$people[0]['seat_label'] ?? null, $people[1]['seat_label'] ?? null]);
        $this->assertSame(['Stalls', 'Online'], array_column($people, 'ticket'));

        // Priya and her guest both join online: no seats at all.
        $priya = $this->makeUser();
        $this->actingAs($priya, 'sanctum')->postJson($this->api($event->uid, 'register'), $this->people([$this->person(['attend_mode' => 'online'])], ['name' => 'Priya Das', 'email' => 'priya@example.test', 'attend_mode' => 'online']))->assertOk();
        $this->assertSame([], $this->seatsOf(EventRegistration::query()->where('user_id', $priya->id)->sole()));
    }

    public function test_tables_rows_numbered_1_2_3_and_standing_in_one_hall_with_passes_for_any_seat(): void
    {
        // Dinner theatre: VIP tables at the front, rows 1-3 behind them (seat 6 of row 3 kept
        // back), standing at the back; a VIP pass, a Standing pass, and General and Child passes
        // for any seat that no other pass is kept for.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Club Hall', 'zones' => [
                ['arrangement' => 'Dinner theatre', 'name' => 'Tables', 'floor' => 'Ground', 'kind' => 'tables', 'rows' => '1-2: 4', 'category' => 'VIP'],
                ['arrangement' => 'Dinner theatre', 'name' => 'Rows', 'floor' => 'Ground', 'kind' => 'numbered', 'rows' => '1-3: 6', 'aisles' => '3', 'blocked' => '3-6', 'category' => 'Gold'],
                ['arrangement' => 'Dinner theatre', 'name' => 'Standing', 'floor' => 'Ground', 'kind' => 'open', 'capacity' => 10, 'category' => 'Regular'],
            ],
        ])->assertCreated();
        $venue = EventVenue::query()->with('zones')->where('name', 'Club Hall')->sole();
        [$tables, $rows, $standing] = $venue->zones->all();
        $this->assertSame([8, 17, 10], $venue->zones->map->capacity()->all());
        $this->assertSame(['1', '2', '3'], array_map('strval', array_keys($rows->layout()->rows)));
        // Rows numbered 1, 2, 3 read as "row-seat"; a table's chair as table and seat.
        $this->assertSame(['Rows 2-4', 'Tables Table 1, seat 2'], [(new Seat($rows, '2', 4))->label(), (new Seat($tables, '1', 2))->label()]);
        $this->actingAs($this->admin)->get("/events/manage/venues/{$venue->uid}/plan")->assertOk()
            ->assertSeeTextInOrder(['Tables', '8 seats at 2 tables', 'Rows', '17 seats in 3 rows', 'Standing', '10 places']);

        $event = $this->newEvent([
            'title' => 'Dinner Theatre', 'is_paid' => true, 'features' => ['venue'], 'venue_id' => $venue->id, 'venue' => 'Club Hall',
            'tickets' => [
                ['name' => 'VIP table', 'price' => 2000, 'for' => 'everyone', 'zone' => 'cat:VIP'],
                ['name' => 'General', 'price' => 800, 'for' => 'adults'],
                ['name' => 'Child', 'price' => 400, 'for' => 'children'],
                ['name' => 'Standing', 'price' => 300, 'for' => 'everyone', 'zone' => 'cat:Regular'],
            ],
        ]);

        // The map: all three kinds side by side; the tables as tables, the rows as 1, 2, 3.
        $map = $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats')->assertOk());
        $this->assertSame(['Tables', 'Rows', 'Standing'], array_column($map['zones'], 'name'));
        $this->assertSame([true, false, false], array_map(fn ($z) => (bool) ($z['tables'] ?? false), $map['zones']));
        $this->assertSame([true, true, false], array_column($map['zones'], 'numbered'));
        $this->assertSame(['1', '2', '3'], array_map('strval', array_column($map['zones'][1]['rows'], 'label')));
        $this->assertSame([6], $map['zones'][1]['rows'][2]['blocked']);

        $child = fn (string $name) => $this->person(['name' => $name, 'age_group' => 'child']);
        $adult = fn (string $name) => $this->person(['name' => $name]);

        // Rahul and his child at VIP table 1: the table decides the pass (VIP is for everyone).
        $rahul = $this->makeUser();
        $this->actingAs($rahul, 'sanctum')->postJson($this->api($event->uid, 'register'), $this->people([$child('Mitu')], ['seats' => ["{$tables->uid}/1/1", "{$tables->uid}/1/2"]]))->assertOk();
        $registration = EventRegistration::query()->where('user_id', $rahul->id)->sole();
        $this->assertSame(['Tables Table 1, seat 1', 'Tables Table 1, seat 2'], $this->seatsOf($registration));
        $this->assertSame(['VIP table', 'VIP table'], array_column(array_values($registration->peopleList()), 'ticket'));

        // Priya and her child in row 1: no pass is kept for the rows, so General and Child.
        $priya = $this->makeUser();
        $body = $this->people([$child('Tuli')], ['name' => 'Priya Das', 'email' => 'priya@example.test', 'seats' => ["{$rows->uid}/1/1", "{$rows->uid}/1/2"]]);
        $this->assertSame(800 + 400, (int) $this->data($this->actingAs($priya, 'sanctum')->postJson($this->api($event->uid, 'quote'), $body))['total']);
        $this->postJson($this->api($event->uid, 'register'), $body)->assertOk();
        $this->assertSame(['General', 'Child'], array_column(array_values(EventRegistration::query()->where('user_id', $priya->id)->sole()->peopleList()), 'ticket'));
        $this->assertSame(['Rows 1-1', 'Rows 1-2'], $this->seatsOf(EventRegistration::query()->where('user_id', $priya->id)->sole()));

        // A seat kept back can't be chosen.
        $dev = $this->makeUser();
        $this->actingAs($dev, 'sanctum')->postJson($this->api($event->uid, 'register'), $this->people([], ['name' => 'Dev Roy', 'email' => 'dev@example.test', 'seats' => ["{$rows->uid}/3/6"]]))->assertStatus(422);

        // Dev's General pass and no seat chosen: the best row seat left, never a VIP table or standing.
        $general = collect(\Iquesters\Event\Support\EventProducts::ticketRows($event->fresh()))->firstWhere('name', 'General');
        $this->postJson($this->api($event->uid, 'register'), $this->people([$adult('Ria')], ['name' => 'Dev Roy', 'email' => 'dev@example.test', 'ticket' => $general['product_id'], 'guests' => [$adult('Ria') + ['ticket' => $general['product_id']]]]))->assertOk();
        $devs = EventPlace::query()->with('zone')->where('registration_id', EventRegistration::query()->where('user_id', $dev->id)->sole()->id)->get();
        $this->assertSame(['Rows'], $devs->map(fn ($p) => $p->zone->name)->unique()->values()->all());

        // Standing: the place decides the pass.
        $mina = $this->makeUser();
        $this->actingAs($mina, 'sanctum')->postJson($this->api($event->uid, 'register'), $this->people([], ['name' => 'Mina Paul', 'email' => 'mina@example.test', 'seats' => [$standing->uid]]))->assertOk();
        $this->assertSame(['Standing'], array_column(array_values(EventRegistration::query()->where('user_id', $mina->id)->sole()->peopleList()), 'ticket'));
        $this->assertSame(['Standing'], $this->seatsOf(EventRegistration::query()->where('user_id', $mina->id)->sole()));
    }

    public function test_an_event_of_several_days_with_seating_keeps_one_seat_for_the_days_chosen(): void
    {
        // Days and sessions saves through foundation: the entities must be there.
        $this->seed(EventSeeder::class);
        $venue = $this->venue();
        $stalls = $venue->zones[0]->uid;
        $first = now()->addMonth()->startOfDay();
        $event = $this->newEvent([
            'title' => 'Book Fair', 'is_paid' => false, 'features' => ['venue', 'schedule'], 'venue_id' => $venue->id,
            'starts_at' => $first->copy()->setTime(10, 0)->format('Y-m-d\TH:i'), 'ends_at' => $first->copy()->addDay()->setTime(18, 0)->format('Y-m-d\TH:i'),
        ]);
        $this->actingAs($this->admin)->putJson(self::FOUNDATION."/entity/update/events/{$event->uid}", ['ask_days' => true])->assertOk();
        auth()->forgetGuards();
        [$one, $two] = $event->days()->get()->all();

        // The form asks the days and has the seat map.
        $rahul = $this->makeUser();
        $form = $this->data($this->actingAs($rahul, 'sanctum')->getJson($this->api($event->uid, 'registration'))->assertOk());
        $this->assertTrue($form['seating']);
        $this->assertContains('days', array_column($form['form']['fields'], 'id'));

        // Rahul and his guest: day 1, seats A2 and A3.
        $this->postJson($this->api($event->uid, 'register'), ['guests' => 1, 'days' => [$one->uid], 'seats' => ["{$stalls}/A/2", "{$stalls}/A/3"]])->assertOk();
        $registration = EventRegistration::query()->where('user_id', $rahul->id)->sole();
        $this->assertSame([(int) $one->id], array_map('intval', $registration->dayIds()));
        $this->assertSame(['Stalls A2', 'Stalls A3'], $this->seatsOf($registration));

        // No day chosen: refused, and no seat is taken.
        $priya = $this->makeUser();
        $this->actingAs($priya, 'sanctum')->postJson($this->api($event->uid, 'register'), ['days' => [], 'seats' => ["{$stalls}/A/4"]])->assertStatus(422);
        $this->assertSame(0, EventPlace::query()->where('held_by', $priya->id)->whereNotNull('registration_id')->count());
        // A seat is the person's for the whole event: A3 is Rahul's even on day 2.
        $this->postJson($this->api($event->uid, 'register'), ['days' => [$two->uid], 'seats' => ["{$stalls}/A/3"]])->assertStatus(422);
        $this->postJson($this->api($event->uid, 'register'), ['days' => [$two->uid], 'seats' => ["{$stalls}/A/4"]])->assertOk();

        // Changing the days keeps the seats.
        $this->actingAs($rahul)->putJson("/events/{$event->uid}/days", ['days' => [$one->uid, $two->uid]])->assertOk();
        $this->assertSame(['Stalls A2', 'Stalls A3'], $this->seatsOf($registration->fresh()));
    }

    public function test_a_paid_event_of_two_days_with_passes_for_one_block_each(): void
    {
        // Days and sessions saves through foundation: the entities must be there.
        $this->seed(EventSeeder::class);
        $venue = $this->venue();
        [$stalls, $lawn] = [$venue->zones[0]->uid, $venue->zones[1]->uid];
        $first = now()->addMonth()->startOfDay();
        $event = $this->newEvent([
            'title' => 'Weekend Fest', 'is_paid' => true, 'features' => ['venue', 'schedule'], 'venue_id' => $venue->id,
            'starts_at' => $first->copy()->setTime(16, 0)->format('Y-m-d\TH:i'), 'ends_at' => $first->copy()->addDay()->setTime(23, 0)->format('Y-m-d\TH:i'),
            'tickets' => [
                ['name' => 'Stalls', 'price' => 800, 'for' => 'everyone', 'zone' => $stalls],
                ['name' => 'Lawn', 'price' => 300, 'for' => 'everyone', 'zone' => $lawn],
            ],
        ]);
        $this->actingAs($this->admin)->putJson(self::FOUNDATION."/entity/update/events/{$event->uid}", ['ask_days' => true])->assertOk();
        auth()->forgetGuards();
        [, $two] = $event->days()->get()->all();

        // Rahul: day 2, Stalls A2 and a lawn place for his guest; each seat's block decides the pass.
        $rahul = $this->makeUser();
        $body = $this->people([$this->person(['name' => 'Asha'])], ['days' => [$two->uid], 'seats' => ["{$stalls}/A/2", $lawn]]);
        $this->assertSame(800 + 300, (int) $this->data($this->actingAs($rahul, 'sanctum')->postJson($this->api($event->uid, 'quote'), $body))['total']);
        $this->postJson($this->api($event->uid, 'register'), $body)->assertOk();
        $registration = EventRegistration::query()->where('user_id', $rahul->id)->sole();
        $this->assertSame([(int) $two->id], array_map('intval', $registration->dayIds()));
        $this->assertSame(['Stalls', 'Lawn'], array_column(array_values($registration->peopleList()), 'ticket'));
        $this->assertSame(['Stalls A2', 'Lawn'], $this->seatsOf($registration));

        // Priya's Lawn pass and no seat chosen: a place on the lawn, never a Stalls seat.
        $lawnPass = collect(\Iquesters\Event\Support\EventProducts::ticketRows($event->fresh()))->firstWhere('name', 'Lawn');
        $priya = $this->makeUser();
        $this->actingAs($priya, 'sanctum')->postJson($this->api($event->uid, 'register'), $this->people([], ['name' => 'Priya Das', 'email' => 'priya@example.test', 'days' => [$two->uid], 'ticket' => $lawnPass['product_id']]))->assertOk();
        $this->assertSame(['Lawn'], $this->seatsOf(EventRegistration::query()->where('user_id', $priya->id)->sole()));
    }
}
