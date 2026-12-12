<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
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

        $this->actingAs($this->admin)->get('/events/manage/venues')->assertOk()->assertSee('Venues');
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
            'tickets' => array_map(fn ($t) => ['product_id' => $t['product_id'], 'name' => $t['name'], 'price' => $t['price'], 'for' => 'everyone', 'zone' => $t['zone'] ?? null], $event->fresh()->paid_settings['tickets']),
        ])->assertStatus(422)->assertJsonValidationErrors('venue_id');

        // Cancelled: the seats are free again.
        $registration->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
    }

    public function test_without_choosing_everyone_gets_the_best_seats_together(): void
    {
        $venue = $this->venue();
        $event = $this->event($venue);
        $stallsTicket = collect($event->paid_settings['tickets'])->firstWhere('name', 'Stalls')['product_id'];

        // The website's form: no seat map. Two in the Stalls: A2 is alone before the aisle (A1 kept back), so A3 and A4.
        $member = $this->makeUser();
        $this->actingAs($member)->postJson('/events/'.$event->uid.'/pay-register', $this->people(0, ['ticket' => $stallsTicket, 'guests' => [['name' => 'Guest A', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg', 'ticket' => $stallsTicket]]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $this->assertSame(['Stalls A3', 'Stalls A4'], array_column($registration->people, 'seat_label'));
        $this->actingAs($member)->get('/events/'.$event->uid)->assertOk()->assertSee('Your seats: Stalls A3 (Gate 1), Stalls A4 (Gate 1)');

        // Check-in names the seats.
        $this->actingAs($this->admin)->postJson('/events/manage/'.$event->uid.'/check-in', ['code' => $registration->uid])
            ->assertJsonPath('registration.seats', ['Stalls A3 (Gate 1)', 'Stalls A4 (Gate 1)']);
    }
}
