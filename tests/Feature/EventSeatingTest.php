<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Support\SeatLayout;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Venue and seating: saved venues with zones and seats; people choose seats, and their ticket follows the zone. */
class EventSeatingTest extends TestCase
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

        return EventVenue::query()->with('zones')->sole();
    }

    private function event(EventVenue $venue): Event
    {
        [$stalls, $lawn] = [$venue->zones[0]->uid, $venue->zones[1]->uid];
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => 'Concert', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true, 'is_paid' => true,
            'features' => ['venue'], 'venue_id' => $venue->id,
            'tickets' => [
                ['name' => 'Stalls', 'price' => 800, 'for' => 'everyone', 'zone' => $stalls],
                ['name' => 'Lawn', 'price' => 300, 'for' => 'everyone', 'zone' => $lawn],
            ],
        ])->assertCreated();

        return Event::query()->sole();
    }

    public function test_a_zone_or_category_tickets_are_for_stays_until_the_event_is_over(): void
    {
        $venue = $this->venue();
        [$stalls, $lawn] = $venue->zones->all();
        $zones = fn (array $stallsRow = [], bool $withLawn = true) => [
            $stallsRow + ['uid' => $stalls->uid, 'name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4', 'category' => 'Gold'],
            ...($withLawn ? [['uid' => $lawn->uid, 'name' => 'Lawn', 'kind' => 'open', 'capacity' => 3]] : []),
        ];
        $save = fn (array $rows) => $this->actingAs($this->admin)->putJson("/events/manage/venues/{$venue->uid}", ['organisation_id' => $this->club->id, 'name' => 'Town Hall', 'city' => 'Kolkata', 'status' => 'active', 'zones' => $rows]);
        $save($zones())->assertOk();
        // Nobody has registered; the "Lawn" pass is for the Lawn, the "Stalls" pass for Gold seats.
        $event = $this->event($venue->fresh('zones'));
        $event->tickets()->orderBy('sort')->firstOrFail()->update(['zone' => 'cat:Gold']);

        $save($zones(withLawn: false))->assertStatus(422)
            ->assertJsonValidationErrors(['zones' => '"Lawn" of Concert is for Lawn: it can\'t be removed. Change the ticket first.']);
        $save($zones(['category' => 'Premium']))->assertStatus(422)
            ->assertJsonValidationErrors(['zones' => '"Stalls" of Concert is for Gold seats: keep that price category, or change the ticket first.']);
        // A zone's new name, or the category's in other letters: still the same seats.
        $save($zones(['name' => 'Front stalls', 'category' => 'GOLD']))->assertOk();

        // Over: the venue is free to change.
        $event->update(['starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(2)]);
        $save($zones(['category' => 'Premium'], withLawn: false))->assertOk();
        $this->assertSame([['Stalls', 'Premium']], $venue->fresh('zones')->zones->map(fn ($z) => [$z->name, $z->category])->all());
    }

    private function people(int $guests, array $extra = []): array
    {
        return $extra + ['name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true,
            'guests' => array_map(fn ($i) => ['name' => 'Guest '.chr(65 + $i), 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg'], $guests ? range(0, $guests - 1) : [])];
    }

    private function data($response): array
    {
        return $response->json('response_schema.data') ?? $response->json('data');
    }

    public function test_a_venue_is_drawn_once_with_its_zones_and_seats(): void
    {
        $venue = $this->venue();
        $this->assertSame(['Stalls', 'Lawn'], $venue->zones->pluck('name')->all());
        $this->assertSame([7, 3], [$venue->zones[0]->capacity(), $venue->zones[1]->capacity()]); // 8 seats, A1 kept back

        // Rows people can't read come back under their own box.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Bad', 'zones' => [['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A to C']],
        ])->assertStatus(422)->assertJsonValidationErrors('zones.0.rows');

        // Only venues of the organisations managed.
        $other = $this->makeOrganisation('Beta Club');
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $other->id, 'name' => 'Theirs', 'zones' => [['name' => 'Lawn', 'kind' => 'open', 'capacity' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('organisation_id');

        // "Add a venue" is a page of its own (its address) with the form to create one; Edit, likewise.
        $this->actingAs($this->admin)->get('/events/manage/venues')->assertOk()->assertSee('Venues')->assertSee('/events/manage/venues/create', false);
        $this->get('/events/manage/venues/create')->assertOk()->assertSee('Add a venue')->assertSee('data-form-mode="create"', false);
        $this->get("/events/manage/venues/{$venue->uid}/edit")->assertOk()->assertSee('Edit Town Hall')->assertSee('data-form-mode="edit"', false);
    }

    public function test_a_theatre_with_a_balcony_and_its_seat_plan(): void
    {
        // Stalls in three blocks (aisles after seats 6 and 18), two seats kept back; the
        // balcony's rows AA, BB, CC, DD as theatres name them; standing at the back.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Town Theatre', 'zones' => [
                ['name' => 'Stalls', 'gate' => 'Gate 1', 'kind' => 'numbered', 'rows' => 'A-H: 24', 'aisles' => '6, 18', 'blocked' => 'A1, A24'],
                ['name' => 'Balcony', 'gate' => 'Gate 2', 'kind' => 'numbered', 'rows' => 'AA-DD: 20', 'aisles' => '10'],
                ['name' => 'Standing', 'kind' => 'open', 'capacity' => 40],
            ],
        ])->assertCreated();

        $venue = EventVenue::query()->where('name', 'Town Theatre')->firstOrFail();
        $this->assertSame(['AA', 'BB', 'CC', 'DD'], array_keys($venue->zones[1]->layout()->rows));
        $this->assertSame(['AA', 'AB', 'AC'], array_keys(SeatLayout::parse('AA-AC: 5')->rows));
        $this->assertSame([190, 80, 40], $venue->zones->map->capacity()->all());

        // Its seat plan (a section of the venue's record): the stage, each zone with its entrance and seats.
        $this->actingAs($this->admin)->get("/events/manage/venues/{$venue->uid}/plan")->assertOk()
            ->assertSeeTextInOrder(['Stage', 'Stalls', 'Entrance: Gate 1', '190 seats in 8 rows', 'Balcony', '80 seats in 4 rows', 'Standing', '40 places'])
            ->assertSee('A1 · nobody can choose it');
        // Only venues of the organisations managed: another club's admin doesn't find it.
        $this->actingAs($this->memberOf($this->makeOrganisation('Beta Club'), 'admin'))->get("/events/manage/venues/{$venue->uid}/plan")->assertNotFound();
    }

    public function test_an_organiser_clicks_seats_on_the_venue_plan_so_nobody_can_choose_them(): void
    {
        $venue = $this->venue(); // Stalls A-B: 4, A1 kept back
        $stalls = $venue->zones[0];
        $click = fn (string $row, int $n, $who = null) => $this->actingAs($who ?? $this->admin)->postJson("/events/manage/venues/{$venue->uid}/seats", ['zone' => $stalls->uid, 'row' => $row, 'number' => $n]);

        // The venue's record (view): the plan is to look at, not to click.
        $this->actingAs($this->admin)->get("/events/manage/venues/{$venue->uid}/plan")->assertOk()
            ->assertDontSee('data-toggle-url', false)->assertDontSee('data-row="B" data-n="2"', false)->assertSee('edit the venue');
        // Editing it: the live plan's seats are buttons; a click writes the seat into the zone's list (saved with the form).
        $this->postJson('/events/manage/venues/preview', ['name' => 'Town Hall', 'zones' => [['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4']]])->assertOk()
            ->assertJsonPath('success', true)->assertSee('data-row=\"B\" data-n=\"2\"', false)->assertSee('Click a seat');
        $this->postJson('/events/manage/venues/blocked', ['rows' => 'A-B: 4', 'blocked' => 'A1', 'row' => 'b', 'number' => 2])->assertOk()->assertJsonPath('data.text', 'A1, B2')->assertJsonPath('data.blocked', true);
        $this->postJson('/events/manage/venues/blocked', ['rows' => 'A-B: 4', 'blocked' => 'A1, B2', 'row' => 'B', 'number' => 2])->assertOk()->assertJsonPath('data.text', 'A1');
        $this->postJson('/events/manage/venues/blocked', ['rows' => 'A-B: 4', 'row' => 'C', 'number' => 1])->assertStatus(422);

        // B2, then B3: the zone's list is written as an organiser would, and fewer seats are left.
        $click('B', 2)->assertOk()->assertJsonPath('data.blocked', true)->assertJsonPath('data.text', 'A1, B2')->assertJsonPath('data.capacity', 6)
            ->assertJsonPath('message', 'Stalls B2: nobody can choose it now.');
        $click('b', 3)->assertOk()->assertJsonPath('data.text', 'A1, B2-B3')->assertJsonPath('data.capacity', 5);
        // B2 again: people can choose it again.
        $click('B', 2)->assertOk()->assertJsonPath('data.blocked', false)->assertJsonPath('data.text', 'A1, B3')->assertJsonPath('message', 'Stalls B2: people can choose it again.');
        // The whole row: written as the row's name. The venue's record (its form) says so too.
        $click('B', 1);
        $click('B', 2);
        $click('B', 4)->assertJsonPath('data.text', 'A1, B')->assertJsonPath('data.capacity', 3);
        $this->assertSame('A1, B', $this->data($this->actingAs($this->admin)->getJson("/events/manage/venues/data/{$venue->uid}"))['zones'][0]['blocked']);
        $this->assertSame('A1, B', $stalls->fresh()->blocked);
        $click('B', 1);
        $click('B', 2);
        $click('B', 3);
        $click('B', 4)->assertJsonPath('data.text', 'A1');

        // A numbered row's seats one by one.
        $this->assertSame('2-3, 2-4', SeatLayout::parse('1-2: 5', null, '2-3')->blockedWith('2', 4, true));

        // A seat someone has at an event stays theirs; one kept for someone registering goes back.
        $event = $this->event($venue);
        $rahul = $this->makeUser();
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(0, ['seats' => ["{$stalls->uid}/A/3"]]))->assertOk();
        $click('A', 3)->assertStatus(422)->assertJsonPath('errors.seat.0', "Stalls A3 is someone's seat at an event: it can't be blocked.");
        $priya = $this->makeUser();
        $this->actingAs($priya, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls->uid}/A/2"]])->assertOk();
        $click('A', 2)->assertOk()->assertJsonPath('data.blocked', true);
        $this->assertSame(0, EventPlace::query()->whereNull('registration_id')->where('held_by', $priya->id)->count());
        $this->assertSame([1, 2], $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'))['zones'][0]['rows'][0]['blocked']);

        // No such seat; another club's admin doesn't find the venue.
        $click('C', 1)->assertStatus(422)->assertJsonValidationErrors('seat');
        $click('B', 1, $this->memberOf($this->makeOrganisation('Beta Club'), 'admin'))->assertNotFound();
    }

    public function test_a_theatre_set_up_two_ways_with_floors_blocks_categories_and_round_tables(): void
    {
        // Theatre: the ground floor in three blocks side by side (centre rows A-B are VIP,
        // the rest Gold; the side blocks Silver), a balcony above (Regular). Banquet: round tables.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Grand Theatre', 'zones' => [
                ['arrangement' => 'Theatre', 'name' => 'Left', 'floor' => 'Ground', 'side' => 'left', 'kind' => 'numbered', 'rows' => 'A-D: 4', 'category' => 'Silver'],
                ['arrangement' => 'Theatre', 'name' => 'Centre', 'floor' => 'Ground', 'side' => 'centre', 'kind' => 'numbered', 'rows' => 'A-D: 6', 'category' => 'Gold', 'row_categories' => 'A-B: VIP'],
                ['arrangement' => 'Theatre', 'name' => 'Right', 'floor' => 'Ground', 'side' => 'right', 'kind' => 'numbered', 'rows' => 'A-D: 4', 'category' => 'Silver'],
                ['arrangement' => 'Theatre', 'name' => 'Balcony', 'floor' => 'Balcony', 'kind' => 'numbered', 'rows' => 'AA-BB: 8', 'category' => 'Regular'],
                ['arrangement' => 'Banquet', 'name' => 'Hall', 'kind' => 'tables', 'rows' => '1-3: 6', 'category' => 'Gold', 'row_categories' => '1: VIP'],
            ],
        ])->assertCreated();
        $venue = EventVenue::query()->with('zones')->where('name', 'Grand Theatre')->sole();
        [$left, $centre, , $balcony, $hall] = $venue->zones->all();
        $this->assertSame(['Theatre', 'Banquet'], \Iquesters\Event\Services\EventVenues::arrangements($venue));
        $this->assertSame([16, 24, 16, 16, 18], $venue->zones->map->capacity()->all());
        $this->assertSame(['VIP', 'Gold', 'VIP'], [$centre->categoryOf('A'), $centre->categoryOf('C'), $hall->categoryOf('1')]);
        $this->assertSame('Hall Table 2, seat 4', (new \Iquesters\Event\Support\Seat($hall, '2', 4))->label());

        // A name once in each arrangement; a category isn't written like a pass value; rows' categories are checked.
        $bad = fn (array $zone) => $this->actingAs($this->admin)->postJson('/events/manage/venues', ['organisation_id' => $this->club->id, 'name' => 'Bad', 'zones' => [
            ['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4'], $zone,
        ]]);
        $bad(['name' => 'stalls', 'kind' => 'numbered', 'rows' => 'A: 2'])->assertStatus(422)->assertJsonValidationErrors('zones.1.name');
        $this->actingAs($this->admin)->postJson('/events/manage/venues', ['organisation_id' => $this->club->id, 'name' => 'Fine', 'zones' => [
            ['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4'], ['arrangement' => 'Concert', 'name' => 'Stalls', 'kind' => 'open', 'capacity' => 50],
        ]])->assertCreated();
        $bad(['name' => 'Box', 'kind' => 'numbered', 'rows' => 'A: 2', 'row_categories' => 'Z: VIP'])->assertStatus(422)->assertJsonValidationErrors('zones.1.row_categories');

        // The plan: both arrangements, the floors, the blocks side by side, the tables, the categories.
        $this->actingAs($this->admin)->get("/events/manage/venues/{$venue->uid}/plan")->assertOk()
            ->assertSeeTextInOrder(['Set up as Theatre', 'Ground', 'Left', 'Centre', 'Right', 'Balcony', 'Set up as Banquet', 'Hall', '18 seats at 3 tables'])
            ->assertSee('class="ev-plan-band"', false)->assertSee('Table 2, seat 4');

        // The event: the venue set up as Theatre; passes for VIP, Gold, Silver and Regular seats.
        $tickets = [['name' => 'VIP', 'price' => 2000, 'for' => 'everyone', 'zone' => 'cat:VIP'], ['name' => 'Gold', 'price' => 1200, 'for' => 'everyone', 'zone' => 'cat:Gold'],
            ['name' => 'Silver', 'price' => 800, 'for' => 'everyone', 'zone' => 'cat:Silver'], ['name' => 'Regular', 'price' => 500, 'for' => 'everyone', 'zone' => 'cat:Regular']];
        $event = fn (array $extra) => $this->actingAs($this->admin)->postJson('/events/manage', $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Gala', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Grand Theatre', 'registration_open' => true, 'is_paid' => true,
            'features' => ['venue'], 'venue_id' => $venue->id, 'tickets' => $tickets,
        ]);
        $event(['venue_arrangement' => 'Concert'])->assertStatus(422)->assertJsonValidationErrors('venue_arrangement');
        $event(['venue_arrangement' => 'Theatre', 'tickets' => [['name' => 'Platinum', 'price' => 3000, 'for' => 'everyone', 'zone' => 'cat:Platinum']]])->assertStatus(422)->assertJsonValidationErrors('tickets.0.zone');
        $event(['venue_arrangement' => 'theatre'])->assertCreated();
        $gala = Event::query()->where('title', 'Gala')->sole();
        $this->assertNull($gala->venue_arrangement); // its first arrangement: kept as none

        // The options: each arrangement, each category and zone.
        $this->assertContains(['value' => 'Banquet', 'label' => 'Grand Theatre: Banquet'], $this->actingAs($this->admin)->getJson('/events/manage/options/arrangements')->json('data'));
        $this->assertContains(['value' => 'cat:VIP', 'label' => 'Grand Theatre: VIP seats'], $this->actingAs($this->admin)->getJson('/events/manage/options/zones')->json('data'));

        // The map people see: the Theatre's zones only, their floors and sides, the categories with colours and prices.
        $map = $this->data($this->getJson('/api/event/v1/public/events/'.$gala->uid.'/seats')->assertOk());
        $this->assertSame(['Left', 'Centre', 'Right', 'Balcony'], array_column($map['zones'], 'name'));
        $this->assertSame([['Ground', 'left'], ['Balcony', null]], [[$map['zones'][0]['floor'], $map['zones'][0]['side']], [$map['zones'][3]['floor'], $map['zones'][3]['side']]]);
        $this->assertSame(['Silver', 'Gold', 'VIP', 'Regular'], array_column($map['categories'], 'name'));
        $this->assertSame(['#64748b', '#ca8a04', '#dc2626', '#2563eb'], array_column($map['categories'], 'color'));
        $this->assertSame([['name' => 'VIP', 'price' => 2000]], array_map(fn ($t) => ['name' => $t['name'], 'price' => (int) $t['price']], $map['categories'][2]['tickets']));
        $this->assertSame(['VIP', 'VIP', null, null], array_map(fn ($r) => $r['category'] ?? null, $map['zones'][1]['rows']));
        $this->assertSame(['VIP', 'Gold'], array_column($map['zones'][1]['tickets'], 'name'));

        // A seat decides the pass: centre A3 is VIP, centre C3 Gold, the balcony Regular.
        $rahul = $this->makeUser();
        $quote = $this->data($this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$gala->uid.'/quote', $this->people(2, ['seats' => ["{$centre->uid}/A/3", "{$centre->uid}/C/3", "{$balcony->uid}/AA/1"]])));
        $this->assertSame(2000 + 1200 + 500, (int) $quote['total']);
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$gala->uid.'/register', $this->people(2, ['seats' => ["{$centre->uid}/A/3", "{$centre->uid}/C/3", "{$balcony->uid}/AA/1"]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $this->assertSame(['VIP', 'Gold', 'Regular'], array_column(array_values($registration->peopleList()), 'ticket'));

        // Someone with Silver passes and no seats chosen: they get Silver seats (a side block), front first.
        $priya = $this->makeUser();
        $silver = collect(\Iquesters\Event\Support\EventProducts::ticketRows($gala->fresh()))->firstWhere('name', 'Silver');
        $this->actingAs($priya, 'sanctum')->postJson('/api/event/v1/me/events/'.$gala->uid.'/register', $this->people(1, ['name' => 'Priya Das', 'email' => 'priya@example.test', 'ticket' => $silver['product_id'], 'guests' => [['name' => 'Guest A', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg', 'ticket' => $silver['product_id']]]]))->assertOk();
        $places = EventPlace::query()->where('registration_id', '!=', $registration->id)->with('zone')->get();
        $this->assertSame(2, $places->count());
        $this->assertSame([['Left', 'Silver']], $places->map(fn ($p) => [$p->zone->name, $p->seat()->category()])->unique()->values()->all());
    }

    public function test_people_choose_their_seats_in_the_app_and_the_ticket_follows_the_zone(): void
    {
        $venue = $this->venue();
        $event = $this->event($venue);
        $stalls = $venue->zones[0]->uid;
        $lawn = $venue->zones[1]->uid;

        // The event says it has seating; the map has both zones, their tickets and A1 kept back.
        $this->assertTrue($this->data($this->getJson('/api/event/v1/public/events/'.$event->uid))['seating']);
        $map = $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats')->assertOk());
        $this->assertSame(['Stalls', 'Lawn'], array_column($map['zones'], 'name'));
        $this->assertSame([[1], [2]], [$map['zones'][0]['rows'][0]['blocked'], $map['zones'][0]['aisles']]);
        $this->assertSame('Stalls', $map['zones'][0]['tickets'][0]['name']);

        // Rahul keeps A3 and A4 while filling in the form; Priya can't have A3.
        $rahul = $this->makeUser();
        $held = $this->data($this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]])->assertOk());
        $this->assertSame([["{$stalls}/A/3", "{$stalls}/A/4"], []], [$held['held'], $held['taken']]);
        $priya = $this->makeUser();
        $held = $this->data($this->actingAs($priya, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3", "{$stalls}/A/1"]])->assertOk());
        $this->assertSame([[], ["{$stalls}/A/3", "{$stalls}/A/1"]], [$held['held'], $held['taken']]);
        $map = $this->data($this->actingAs($priya, 'sanctum')->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'));
        $this->assertSame([3, 4], $map['zones'][0]['rows'][0]['taken']);

        // The total follows the seats: two in the Stalls.
        $quote = $this->data($this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/quote', $this->people(1, ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]])));
        $this->assertSame(1600, (int) $quote['total']);

        // One seat for two people isn't enough.
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(1, ['seats' => ["{$stalls}/A/3"]]))->assertStatus(422);

        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(1, ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]]))->assertOk();
        $order = Order::query()->sole();
        $this->assertSame('1600.00', $order->total);
        $registration = EventRegistration::query()->sole();
        $this->assertSame(2, EventPlace::query()->where('registration_id', $registration->id)->count());
        $this->assertSame(0, EventPlace::query()->whereNull('registration_id')->where('held_by', $rahul->id)->count());

        // Their pass shows the seats and the entrance.
        $people = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid))['people'];
        $this->assertSame([['Stalls A3', 'Gate 1'], ['Stalls A4', 'Gate 1']], array_map(fn ($p) => [$p['seat'], $p['gate']], $people));

        // Priya on the lawn: an open zone, the cheaper ticket.
        $this->actingAs($priya, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(0, ['name' => 'Priya Das', 'email' => 'priya@example.test', 'seats' => [$lawn]]))->assertOk();
        $this->assertSame('300.00', Order::query()->latest('id')->first()->total);

        // The organisers' seat map shows who sits where; once people have seats, the venue stays.
        $this->actingAs($this->admin)->get('/events/manage/'.$event->uid.'/seats')->assertOk()->assertSee('Rahul Sen');
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid, [
            'organisation_id' => $this->club->id, 'title' => 'Concert', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true, 'is_paid' => true,
            'features' => ['venue'], 'venue_id' => null,
            'tickets' => array_map(fn ($t) => ['product_id' => $t['product_id'], 'name' => $t['name'], 'price' => $t['price'], 'for' => 'everyone', 'zone' => $t['zone'] ?? null], \Iquesters\Event\Support\EventProducts::ticketRows($event->fresh())),
        ])->assertStatus(422)->assertJsonValidationErrors('venue_id');

        // Cancelled: the seats are free again.
        $registration->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
    }

    public function test_changing_who_comes_starts_from_the_seats_already_theirs(): void
    {
        $venue = $this->venue();
        $event = $this->event($venue);
        $stalls = $venue->zones[0]->uid;
        $rahul = $this->makeUser();
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(1, ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]]))->assertOk();
        $registration = EventRegistration::query()->sole();

        // The change form says the seats come first; the map shows A3 and A4 as theirs.
        $this->assertTrue($this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/events/'.$event->uid.'/change')->assertOk())['seating']);
        $map = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'));
        $this->assertSame([[3, 4], []], [$map['zones'][0]['rows'][0]['mine'], $map['zones'][0]['rows'][0]['taken']]);

        // Choosing them again (and A2, free, for a third person) keeps them theirs: none "taken";
        // only the new seat is kept for a while.
        $held = $this->data($this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4", "{$stalls}/A/2"]])->assertOk());
        $this->assertSame([["{$stalls}/A/3", "{$stalls}/A/4", "{$stalls}/A/2"], []], [$held['held'], $held['taken']]);
        $this->assertNotNull($held['until']);
        // Only their own seats: nothing new kept, so no time.
        $own = $this->data($this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]])->assertOk());
        $this->assertSame([2, null], [count($own['held']), $own['until']]);

        // Someone else still can't have them.
        $priya = $this->makeUser();
        $held = $this->data($this->actingAs($priya, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3"]])->assertOk());
        $this->assertSame(["{$stalls}/A/3"], $held['taken']);

        // Three people now, with A2, A3 and A4: saved.
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4", "{$stalls}/A/2"]])->assertOk();
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/change', $this->people(2, ['seats' => ["{$stalls}/A/3", "{$stalls}/A/4", "{$stalls}/A/2"]]))->assertOk();
        $this->assertSame([2, 3, 4], EventPlace::query()->where('registration_id', $registration->id)->orderBy('seat_number')->pluck('seat_number')->map(fn ($n) => (int) $n)->all());
    }

    public function test_the_hold_time_runs_from_the_first_seat_chosen(): void
    {
        $venue = $this->venue();
        $event = $this->event($venue);
        $stalls = $venue->zones[0]->uid;
        $hold = fn ($user, array $seats) => $this->data($this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => $seats])->assertOk());
        $rahul = $this->makeUser();

        $first = $hold($rahul, ["{$stalls}/A/3"]);
        $this->assertSame(now()->addMinutes(10)->utc()->format('Y-m-d\TH:i'), substr($first['until'], 0, 16));

        // Three minutes later a second seat is added: the time carries on, it doesn't start again.
        $this->travel(3)->minutes();
        $more = $hold($rahul, ["{$stalls}/A/3", "{$stalls}/A/4"]);
        $this->assertSame($first['until'], $more['until']);
        $this->assertSame(2, EventPlace::query()->where('held_by', $rahul->id)->where('held_until', \Illuminate\Support\Carbon::parse($first['until']))->count());

        // Once the time has run out, choosing again starts a new ten minutes.
        $this->travel(8)->minutes();
        $again = $hold($rahul, ["{$stalls}/A/2"]);
        $this->assertSame(now()->addMinutes(10)->utc()->format('Y-m-d\TH:i'), substr($again['until'], 0, 16));
    }

    public function test_without_choosing_everyone_gets_the_best_seats_together(): void
    {
        $venue = $this->venue();
        $event = $this->event($venue);
        $stallsTicket = collect(\Iquesters\Event\Support\EventProducts::ticketRows($event, true))->firstWhere('name', 'Stalls')['product_id'];

        // The website's form: no seat map. Two in the Stalls: A2 is alone before the aisle (A1 kept back), so A3 and A4.
        $member = $this->makeUser();
        $this->actingAs($member)->postJson('/events/'.$event->uid.'/pay-register', $this->people(0, ['ticket' => $stallsTicket, 'guests' => [['name' => 'Guest A', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg', 'ticket' => $stallsTicket]]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $this->assertSame(['Stalls A3', 'Stalls A4'], array_column($registration->peopleList(), 'seat_label'));
        $this->actingAs($member)->get('/events/'.$event->uid)->assertOk()->assertSee('Your seats: Stalls A3 (Gate 1), Stalls A4 (Gate 1)');

        // Check-in names each one's seat, once it is paid.
        $registration->update(['status' => EventRegistration::STATUS_REGISTERED]);
        $this->actingAs($this->admin)->postJson('/events/manage/'.$event->uid.'/check-in', ['code' => $registration->uid])
            ->assertJsonPath('response_schema.data.people.0.detail', 'Stalls A3 (Gate 1)')->assertJsonPath('response_schema.data.people.1.detail', 'Stalls A4 (Gate 1)');
    }

    public function test_seats_with_tickets_of_their_own_stay_for_those_tickets(): void
    {
        $venue = $this->venue();
        [$stalls, $lawn] = [$venue->zones[0]->uid, $venue->zones[1]->uid];
        // Stalls: adults only, on their own ticket. Children: one ticket for any seat.
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => 'Concert', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true, 'is_paid' => true,
            'features' => ['venue'], 'venue_id' => $venue->id,
            'tickets' => [
                ['name' => 'Stalls', 'price' => 800, 'for' => 'adults', 'zone' => $stalls],
                ['name' => 'Lawn', 'price' => 300, 'for' => 'adults', 'zone' => $lawn],
                ['name' => 'Child', 'price' => 0, 'for' => 'children'],
            ],
        ])->assertCreated();
        $event = Event::query()->sole();
        $child = fn () => ['name' => 'Mini', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'child', 'meal' => 'veg'];

        // A Stalls seat for the child: the free Child ticket isn't for it.
        $rahul = $this->makeUser();
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(0, ['guests' => [$child()], 'seats' => ["{$stalls}/A/3", "{$stalls}/A/4"]]))
            ->assertStatus(422);
        $this->assertSame(0, EventRegistration::query()->count());

        // Without choosing (the website): the child's seat is one no ticket of its own is for (none here), never a Stalls one.
        $priya = $this->makeUser();
        $stallsTicket = collect(\Iquesters\Event\Support\EventProducts::ticketRows($event->fresh()))->firstWhere('name', 'Stalls')['product_id'];
        $this->actingAs($priya)->postJson('/events/'.$event->uid.'/pay-register', $this->people(0, ['email' => 'priya@example.test', 'ticket' => $stallsTicket, 'guests' => [$child()]]))
            ->assertStatus(422)->assertJsonPath('message', 'No seats are left.');
        $this->assertSame(0, EventPlace::query()->whereNotNull('registration_id')->count());
    }
}
