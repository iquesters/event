<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Product;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Event\Support\PassesLeft;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;
use Laravel\Sanctum\Sanctum;

/** What an event's page says about how many tickets are left, and when nobody can get one any more. */
class PassesLeftTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function event(array $tickets, array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Concert', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true, 'is_paid' => true,
            'tickets' => $tickets,
        ])->assertCreated();
        auth()->forgetGuards();

        return Event::query()->sole();
    }

    /** So many of a ticket sold (or kept for an unpaid order). */
    private function sold(Event $event, string $ticket, int $sold): void
    {
        $id = collect(\Iquesters\Event\Support\EventProducts::ticketRows($event, true))->firstWhere('name', $ticket)['product_id'];
        Product::query()->whereKey($id)->update(['stock_reserved' => $sold]);
    }

    /** The event as the website and the app read it. */
    private function page(Event $event): array
    {
        return $this->getJson('/api/event/v1/public/events/'.$event->uid)->assertOk()->json('response_schema.data');
    }

    public function test_the_event_and_each_ticket_say_how_many_are_left(): void
    {
        $event = $this->event([
            ['name' => 'Gold', 'price' => 900, 'for' => 'everyone', 'limit' => 20],
            ['name' => 'Silver', 'price' => 500, 'for' => 'everyone', 'limit' => 100],
            ['name' => 'Child', 'price' => 0, 'for' => 'children', 'limit' => 50],
        ]);
        $words = fn (array $page) => [$page['passes']['label'], ...array_column($page['tickets'], 'availability_label')];

        // Nothing sold: no numbers, whatever the size.
        $this->assertSame(['Tickets available', null, null, null], $words($this->page($event)));

        $this->sold($event, 'Gold', 17);
        $this->sold($event, 'Silver', 75);
        $this->assertSame(['Filling fast', 'Only 3 left', 'Filling fast', null], $words($this->page($event)));

        // One kind sold out: the others can still be had; that one can't be chosen in the form.
        $this->sold($event, 'Gold', 20);
        $this->sold($event, 'Silver', 95);
        $page = $this->page($event);
        $this->assertSame(['Only 5 tickets left', 'Sold out', 'Only 5 left', null], $words($page));
        $this->assertSame(['low', false, null], [$page['passes']['availability'], $page['passes']['sold_out'], $page['passes']['note']]);
        Sanctum::actingAs($this->makeUser());
        $form = '/api/event/v1/me/events/'.$event->uid.'/registration';
        $data = $this->getJson($form)->assertOk()->json('response_schema.data');
        $this->assertTrue($data['may_register']);
        $options = collect($this->ticketOptions($data['form']['fields']))->keyBy(fn (array $o) => explode(' · ', $o['label'])[0]);
        $this->assertStringEndsWith('· Sold out', $options['Gold']['label']);
        $this->assertSame([true, false], [$options['Gold']['disabled'] ?? false, $options['Silver']['disabled'] ?? false]);

        // Only children's left: nobody can register, the page and the form say so.
        $this->sold($event, 'Silver', 100);
        $page = $this->page($event);
        $this->assertSame(['Sold out', 'Sold out', 'Sold out', null], $words($page));
        $this->assertTrue($page['passes']['sold_out']);
        $this->getJson($form)->assertOk()->assertJsonPath('response_schema.data.may_register', false)->assertJsonPath('response_schema.data.reason', 'Sold out.');
        $public = $this->get('/e/'.$event->uid)->assertOk()->assertDontSee('Get tickets');
        // Said once, by the line itself: no switched-off button that repeats it.
        $this->assertSame(1, substr_count($public->getContent(), 'Sold out'));

        // An unpaid order ran out: its ticket is there again.
        $this->sold($event, 'Silver', 99);
        $this->assertSame('Only 1 ticket left', $this->page($event)['passes']['label']);

        // Registration closed by the organiser: that is why, not sold out.
        $this->sold($event, 'Silver', 100);
        $event->forceFill(['registration_open' => false])->save();
        $this->assertFalse($this->page($event)['passes']['sold_out']);
    }

    public function test_the_events_places_limit_its_tickets_too(): void
    {
        // A free event: its places only.
        $free = $this->makeEvent($this->club, ['visibility' => 'public', 'capacity' => 10]);
        $this->assertSame('Tickets available', $this->page($free)['passes']['label']);
        $free->registrations()->create(['user_id' => $this->makeUser()->id, 'name' => 'Asha', 'email' => 'asha@example.test', 'status' => 'registered', 'guests' => 7]);
        $this->assertSame('Only 2 tickets left', $this->page($free)['passes']['label']);
        $free->registrations()->create(['user_id' => $this->makeUser()->id, 'name' => 'Ravi', 'email' => 'ravi@example.test', 'status' => 'registered', 'guests' => 1]);
        $page = $this->page($free);
        $this->assertSame(['Sold out', true, false], [$page['passes']['label'], $page['passes']['sold_out'], $page['registration_open']]);

        // It can't be worked out: the event still opens.
        $this->partialMock(EventSeating::class, function ($seating) {
            $seating->shouldReceive('isOn')->andReturn(true);
            $seating->shouldReceive('seatsLeftFor')->andThrow(new \RuntimeException('No seats.'));
        });
        $this->assertSame(['Tickets available', false], [$this->page($free)['passes']['label'], $this->page($free)['passes']['sold_out']]);
    }

    public function test_full_in_person_can_still_be_joined_online(): void
    {
        $event = $this->event([
            ['name' => 'Hall', 'price' => 600, 'for' => 'everyone', 'attend' => 'in_person'],
            ['name' => 'Online', 'price' => 200, 'for' => 'everyone', 'attend' => 'online', 'limit' => 10],
        ], ['location_type' => 'hybrid', 'online_url' => 'https://meet.example.test/concert']);
        $event->forceFill(['capacity' => 1])->save();
        $event->registrations()->create(['user_id' => $this->makeUser()->id, 'name' => 'Asha', 'email' => 'asha@example.test', 'status' => 'registered', 'guests' => 0, 'attend_mode' => 'in_person'])
            ->savePeople([['name' => 'Asha', 'attend_mode' => 'in_person']]);

        $page = $this->page($event);
        $this->assertSame(0, $page['seats_left']);
        $this->assertSame(['Tickets available', 'In person is full: you can still join online.', false], [$page['passes']['label'], $page['passes']['note'], $page['passes']['sold_out']]);
        $this->assertSame(['Sold out', null], array_column($page['tickets'], 'availability_label'));

        // Online sold out as well.
        $this->sold($event, 'Online', 10);
        $page = $this->page($event);
        $this->assertSame(['Sold out', null, true], [$page['passes']['label'], $page['passes']['note'], $page['passes']['sold_out']]);
    }

    public function test_with_seating_the_free_seats_count(): void
    {
        // Stalls: rows A and B with 4 seats, A1 kept back, Gold. Lawn: 10 people.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Town Hall', 'city' => 'Kolkata', 'status' => 'active',
            'zones' => [
                ['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4', 'blocked' => 'A1', 'category' => 'Gold'],
                ['name' => 'Lawn', 'kind' => 'open', 'capacity' => 10],
            ],
        ])->assertCreated();
        [$stalls, $lawn] = EventVenue::query()->with('zones')->sole()->zones->all();
        $event = $this->event([
            ['name' => 'Gold', 'price' => 800, 'for' => 'everyone', 'zone' => 'cat:Gold'],
            ['name' => 'Any seat', 'price' => 300, 'for' => 'everyone'],
        ], ['features' => ['venue'], 'venue_id' => $stalls->venue_id]);
        $labels = fn (array $page) => [$page['passes']['label'], ...array_column($page['tickets'], 'availability_label')];
        $hold = fn (int $zone, ?string $row, ?int $seat, int $by) => EventPlace::query()->create(['event_id' => $event->id, 'zone_id' => $zone, 'seat_row' => $row, 'seat_number' => $seat, 'person' => 0, 'held_by' => $by, 'held_until' => now()->addMinutes(10)]);
        $this->assertSame(['Tickets available', null, null], $labels($this->page($event)));

        // Five of the seven Gold seats are kept by someone registering.
        $me = $this->makeUser();
        foreach ([['A', 2], ['A', 3], ['A', 4], ['B', 1], ['B', 2]] as [$row, $seat]) {
            $hold($stalls->id, $row, $seat, $me->id);
        }
        $this->assertSame(['Tickets available', 'Only 2 left', null], $labels($this->page($event)));

        // "Any seat" isn't for the Gold ones: only the lawn's places are left for it.
        for ($i = 0; $i < 10; $i++) {
            $hold($lawn->id, null, null, $me->id);
        }
        $this->assertSame(['Only 2 tickets left', 'Only 2 left', 'Sold out'], $labels($this->page($event)));
        $hold($stalls->id, 'B', 3, $me->id);
        $hold($stalls->id, 'B', 4, $me->id);
        $this->assertTrue($this->page($event)['passes']['sold_out']);

        // Not to the one who keeps them: they are registering with them.
        $this->assertFalse(PassesLeft::of($event->fresh(), $me->id)['sold_out']);
        Sanctum::actingAs($me);
        $this->getJson('/api/event/v1/me/events/'.$event->uid.'/registration')->assertOk()->assertJsonPath('response_schema.data.may_register', true);

        // Their time ran out: free again.
        $this->travel(11)->minutes();
        $this->assertSame(['Tickets available', null, null], $labels($this->page($event)));
    }

    /** The registration form's list of tickets to choose from. */
    private function ticketOptions(array $fields): array
    {
        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }
            if (($field['id'] ?? null) === 'ticket' && isset($field['options'])) {
                return $field['options'];
            }
            if ($found = $this->ticketOptions($field)) {
                return $found;
            }
        }

        return [];
    }
}
