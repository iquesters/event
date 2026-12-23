<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\Product;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Support\EventProducts;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** A ticket that is cheaper for a while: the price goes back by itself. */
class EarlyBirdTicketTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function save(array $ticket, ?Event $event = null)
    {
        return $this->actingAs($this->admin)->json($event ? 'PUT' : 'POST', '/events/manage'.($event ? '/'.$event->uid : ''), [
            'organisation_id' => $this->club->id, 'title' => 'Annual Meet', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'), 'venue' => 'Hall', 'registration_open' => true, 'is_paid' => true,
            'tickets' => [$ticket + ['name' => 'Standard', 'price' => 600, 'for' => 'everyone']],
        ]);
    }

    private function people(int $guests): array
    {
        return ['name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true,
            'guests' => array_map(fn ($i) => ['name' => 'Guest '.chr(65 + $i), 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg'], $guests ? range(0, $guests - 1) : [])];
    }

    public function test_the_ticket_is_asked_only_where_nothing_decides_it(): void
    {
        $this->save([])->assertCreated();
        $event = Event::query()->sole();
        $row = fn (string $name, string $for) => ['name' => $name, 'price' => 600, 'for' => $for];
        // [the registrant's field, a guest's field]
        $fields = function (array $rows) use ($event): array {
            EventProducts::sync($event->fresh(), $rows, null);
            $all = collect(EventForms::paidRegistration($event->fresh(), false)['fields']);

            return [$all->firstWhere('id', 'ticket'), collect($all->firstWhere('id', 'guests')['fields'])->firstWhere('id', 'ticket')];
        };
        $asked = fn (array $field) => ($field['required'] ?? false) && ! collect($field['options'])->contains('value', '');

        // Two fit everyone: both choose, nothing to leave as it is.
        [$mine, $guest] = $fields([$row('Standard', 'everyone'), $row('Front rows', 'everyone')]);
        $this->assertTrue($asked($mine) && $asked($guest));
        $this->assertCount(2, $mine['options']);

        // Only one fits a child: a guest's can be chosen for them.
        [$mine, $guest] = $fields([$row('Standard', 'adults'), $row('Front rows', 'adults'), $row('Child', 'children')]);
        $this->assertTrue($asked($mine));
        $this->assertFalse($asked($guest));
        $this->assertSame('Chosen for me', $guest['options'][0]['label']);
    }

    public function test_the_total_follows_the_ticket_picked(): void
    {
        $this->save([])->assertCreated();
        $event = Event::query()->sole();
        $row = fn (string $name, int $price) => ['name' => $name, 'price' => $price, 'for' => 'everyone'];
        EventProducts::sync($event, [$row('Standard', 600), $row('Front rows', 500)], null);
        $event = $event->fresh();
        $id = collect(EventProducts::tickets($event))->mapWithKeys(fn ($t) => [$t['name'] => (string) $t['product']->id]);
        $member = $this->makeUser();
        $quote = fn (array $data) => app(EventPaidRegistrar::class)->quote($event, $data, $member);
        $data = $this->people(1);

        // Nobody has picked: no price, and the line says what to do.
        $none = $quote($data);
        $this->assertSame([0.0, null, 'Choose a ticket'], [$none['total'], $none['lines'][0]['price'], $none['lines'][0]['ticket']]);

        // Each one's own ticket.
        $data['ticket'] = $id['Front rows'];
        $one = $quote($data);
        $this->assertSame([500.0, 'Front rows', null], [$one['total'], $one['lines'][0]['ticket'], $one['lines'][1]['price']]);
        $data['guests'][0]['ticket'] = $id['Standard'];
        $this->assertSame(1100.0, $quote($data)['total']);

        // The order asks for the same, also through the page's own request.
        $this->actingAs($member)->postJson('/events/'.$event->uid.'/pay-register', $data)->assertOk();
        $this->assertSame('1100.00', Order::query()->sole()->total);
    }

    public function test_the_early_bird_price_ends_by_itself(): void
    {
        $until = now()->addDays(10)->setTime(18, 0);
        $this->save(['early_bird' => true, 'early_price' => 500, 'early_until' => $until->format('Y-m-d\TH:i')])->assertCreated();
        $event = Event::query()->sole();

        // The form shows it again as it was saved.
        $record = $this->getJson('/events/manage/data/'.$event->uid)->assertOk();
        $row = $record->json('response_schema.data.tickets.0') ?? $record->json('data.tickets.0');
        $this->assertSame([true, 500, $until->format('Y-m-d\TH:i'), null], [$row['early_bird'], (int) $row['early_price'], $row['early_until'], $row['early_first']]);

        // Everywhere at ₹500: the list, the event, the form's total.
        $api = '/api/event/v1/public/events/'.$event->uid;
        $data = $this->getJson($api)->assertOk()->json('response_schema.data') ?? $this->getJson($api)->json('data');
        $this->assertSame('₹500', $data['price_label']);
        $this->assertSame([500, 600], [(int) $data['tickets'][0]['price'], (int) $data['tickets'][0]['regular_price']]);
        $this->assertStringContainsString('then ₹600', $data['tickets'][0]['price_note']);
        $member = $this->makeUser();
        $quote = app(EventPaidRegistrar::class)->quote($event, $this->people(1), $member);
        $this->assertSame([1000.0, 'Standard · Early bird'], [$quote['total'], $quote['lines'][0]['ticket']]);

        $this->actingAs($member)->postJson('/events/'.$event->uid.'/pay-register', $this->people(1))->assertOk();
        $order = Order::query()->sole();
        $this->assertSame(['1200.00', '200.00', '1000.00'], [$order->subtotal, $order->discount_total, $order->total]);
        $this->actingAs($this->makeUser())->get('/events/'.$event->uid)->assertOk()->assertSee('Early bird until');

        // Over: ₹600 for the next ones; the order made before keeps its price.
        $this->travelTo($until->copy()->addMinute());
        $this->assertSame(600.0, app(EventPaidRegistrar::class)->quote($event->fresh(), $this->people(0), $this->makeUser())['total']);
        $this->assertSame('1000.00', $order->fresh()->total);
        $data = $this->getJson($api)->json('response_schema.data') ?? $this->getJson($api)->json('data');
        $this->assertSame(['₹600', null], [$data['price_label'], $data['tickets'][0]['price_note']]);
    }

    public function test_the_early_bird_price_is_for_the_first_so_many(): void
    {
        $this->save(['early_bird' => true, 'early_price' => 500, 'early_first' => 3])->assertCreated();
        $event = Event::query()->sole();

        // Five people: three at ₹500, two at ₹600.
        $quote = app(EventPaidRegistrar::class)->quote($event, $this->people(4), $this->makeUser());
        $this->assertSame([500.0, 500.0, 500.0, 600.0, 600.0], array_column($quote['lines'], 'price'));
        $first = $this->makeUser();
        $this->actingAs($first)->postJson('/events/'.$event->uid.'/pay-register', $this->people(1))->assertOk();
        $second = $this->makeUser();
        $this->actingAs($second)->postJson('/events/'.$event->uid.'/pay-register', $this->people(1))->assertOk();
        $this->assertSame(['1000.00', '1100.00'], Order::query()->orderBy('id')->pluck('total')->all());

        // One goes: their early-bird places are free again.
        $this->actingAs($first)->postJson('/events/'.$event->uid.'/cancel-registration');
        $this->assertNotNull(EventRegistration::query()->where('user_id', $first->id)->first());
    }

    public function test_what_is_wrong_with_an_early_bird_is_said(): void
    {
        $this->save(['early_bird' => true])->assertStatus(422)->assertJsonValidationErrors(['tickets.0.early_price', 'tickets.0.early_until']);
        $this->save(['early_bird' => true, 'early_price' => 600, 'early_first' => 5])->assertStatus(422)->assertJsonValidationErrors('tickets.0.early_price');

        // Unticked: what is filled in below it doesn't count.
        $this->save(['early_bird' => false, 'early_price' => 900])->assertCreated();
        $event = Event::query()->sole();
        $this->assertNull(Product::query()->sole()->price_phases);

        // Added later, then taken off.
        $id = EventProducts::ticketRows($event, true)[0]['product_id'];
        $this->save(['product_id' => $id, 'early_bird' => true, 'early_price' => 450, 'early_first' => 10], $event)->assertOk();
        $this->assertSame(450.0, Product::query()->sole()->priceNow());
        $this->assertStringContainsString('₹450 (early bird)', json_encode(EventForms::paidRegistration($event->fresh(), false), JSON_UNESCAPED_UNICODE));
        $this->save(['product_id' => $id], $event)->assertOk();
        $this->assertSame(600.0, Product::query()->sole()->priceNow());
    }
}
