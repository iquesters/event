<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\ProductDiscount;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;
use Laravel\Sanctum\Sanctum;

/** An event's codes (free passes and money off): made by its organisers, typed when registering. */
class EventCodeTest extends TestCase
{
    private const API = '/api/event/v1/me/events/';

    private Organisation $club;

    private $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
        $this->event = $this->paidEvent('Annual Meet');
    }

    private function paidEvent(string $title): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => $title, 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'), 'venue' => 'Hall', 'registration_open' => true, 'is_paid' => true,
            'tickets' => [['name' => 'Standard', 'price' => 600, 'for' => 'adults'], ['name' => 'Child', 'price' => 200, 'for' => 'children']],
        ])->assertCreated();

        return Event::query()->where('title', $title)->firstOrFail();
    }

    private function makeCode(array $about = [], ?Event $event = null)
    {
        return $this->actingAs($this->admin)->postJson('/events/manage/'.($event ?? $this->event)->uid.'/codes', $about + [
            'name' => 'Speakers', 'code' => 'SPEAKER', 'what' => 'free',
        ]);
    }

    private function me(array $about = []): array
    {
        return $about + ['name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true];
    }

    private function guest(string $name, string $age = 'adult'): array
    {
        return ['name' => $name, 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => $age, 'meal' => 'veg'];
    }

    private function registerAs($user, array $data)
    {
        return $this->actingAs($user)->postJson('/events/'.$this->event->uid.'/pay-register', $this->me($data));
    }

    private function fieldIds(string $slug): array
    {
        return array_column($this->openedForm($slug)['fields'], 'id');
    }

    public function test_the_form_asks_for_a_code_only_when_there_is_one(): void
    {
        $slug = EventForms::paidRegistrationSlug($this->event);
        $this->assertNotContains('code', $this->fieldIds($slug));

        $this->makeCode()->assertOk();
        $this->assertContains('code', $this->fieldIds($slug));
        $this->assertContains('code', $this->fieldIds(EventForms::paidChangeSlug($this->event)));
        $this->assertContains('code', $this->fieldIds(EventForms::addAttendeeSlug($this->event)));
        // Another event of the same organisation doesn't ask.
        $other = $this->paidEvent('Picnic');
        $this->assertNotContains('code', $this->fieldIds(EventForms::paidRegistrationSlug($other)));

        ProductDiscount::query()->sole()->update(['status' => 'inactive']);
        $this->assertNotContains('code', $this->fieldIds($slug));
    }

    public function test_a_free_pass_registers_at_once_with_nothing_to_pay(): void
    {
        $this->makeCode(['max_uses' => 5])->assertOk();
        $this->registerAs($this->makeUser(), ['code' => 'speaker', 'guests' => [$this->guest('Bina')]])->assertOk();

        $registration = EventRegistration::query()->sole();
        $this->assertSame(EventRegistration::STATUS_REGISTERED, $registration->status);
        $order = $registration->order;
        $this->assertSame([Order::STATUS_PAID, '0.00', 'SPEAKER'], [$order->status, $order->total, $order->discount_code]);
        $this->assertSame(2, ProductDiscount::query()->sole()->redemptions()->count());

        // The organisers see it.
        $row = $this->actingAs($this->admin)->getJson('/events/manage/'.$this->event->uid.'/attendees/data')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['Free pass SPEAKER', '₹0'], [$row['code_label'], $row['total_label']]);
        $this->get('/events/manage/registrations/'.$registration->uid.'/summary')->assertOk()->assertSee('Free pass')->assertSee('SPEAKER');
        $this->assertStringContainsString('SPEAKER', $this->get('/events/manage/'.$this->event->uid.'/attendees.csv')->streamedContent());

        // Cancelled: the passes are free for others.
        $this->actingAs($registration->user)->deleteJson('/events/'.$this->event->uid.'/register')->assertOk();
        $this->assertSame(0, ProductDiscount::query()->sole()->redemptions()->count());
    }

    public function test_money_off_leaves_the_rest_to_pay(): void
    {
        $this->makeCode(['code' => 'EARLY', 'what' => 'percent', 'percent' => 25])->assertOk();
        $this->registerAs($this->makeUser(), ['code' => 'EARLY', 'guests' => [$this->guest('Tara', 'child')]])->assertOk();
        $registration = EventRegistration::query()->sole();
        // ₹600 + ₹200, less 25%.
        $this->assertSame([EventRegistration::STATUS_AWAITING_PAYMENT, '600.00', '200.00'], [$registration->status, $registration->order->total, $registration->order->discount_total]);
        $row = $this->actingAs($this->admin)->getJson('/events/manage/'.$this->event->uid.'/attendees/data')->json('response_schema.data.0');
        $this->assertSame('Code EARLY', $row['code_label']);
    }

    public function test_a_wrong_code_is_said_on_its_field_and_nothing_is_made(): void
    {
        $this->makeCode(['max_uses' => 1])->assertOk();
        $this->registerAs($this->makeUser(), ['code' => 'NOPE'])->assertStatus(422)->assertJsonPath('errors.code.0', 'This code is not valid.');
        $this->assertSame(0, EventRegistration::query()->count());

        $this->registerAs($this->makeUser(), ['code' => 'SPEAKER'])->assertOk();
        $this->registerAs($this->makeUser(), ['code' => 'SPEAKER', 'email' => 'b@example.test'])->assertStatus(422)->assertJsonPath('errors.code.0', 'This code has already been used up.');

        // Another event's code.
        $other = $this->paidEvent('Picnic');
        $this->makeCode(['code' => 'PICNIC'], $other)->assertOk();
        $this->registerAs($this->makeUser(), ['code' => 'PICNIC', 'email' => 'c@example.test'])->assertStatus(422)->assertJsonPath('errors.code.0', "This code isn't for what you chose.");
    }

    public function test_the_total_shows_what_the_code_does(): void
    {
        $this->makeCode(['max_uses' => 1])->assertOk();
        $user = $this->makeUser();
        $quote = $this->actingAs($user)->postJson('/events/'.$this->event->uid.'/pay-quote', $this->me(['code' => 'speaker', 'guests' => [$this->guest('Bina')]]))->assertOk()->json('data');
        $this->assertEquals(['lines' => [
            ['who' => 'Rahul Sen', 'ticket' => 'Standard', 'price' => 600, 'discount' => 600],
            ['who' => 'Bina', 'ticket' => 'Standard', 'price' => 600, 'discount' => 0],
        ], 'donation' => 0, 'discount' => 600, 'code' => ['code' => 'SPEAKER', 'ok' => true, 'message' => 'SPEAKER: free for 1 of 2; the code has no more uses.'], 'total' => 600], $quote);

        $wrong = $this->postJson('/events/'.$this->event->uid.'/pay-quote', $this->me(['code' => 'nope']))->assertOk()->json('data');
        $this->assertEquals([600, 0, ['code' => 'NOPE', 'ok' => false, 'message' => 'This code is not valid.']], [$wrong['total'], $wrong['discount'], $wrong['code']]);
        $none = $this->postJson('/events/'.$this->event->uid.'/pay-quote', $this->me())->assertOk()->json('data');
        $this->assertEquals([600, null], [$none['total'], $none['code']]);
        // A half-filled form, or something odd in the field: still a total.
        $this->postJson('/events/'.$this->event->uid.'/pay-quote', ['code' => ['x']])->assertOk()->assertJsonPath('data.code', null);
    }

    public function test_guessing_codes_is_stopped_after_fifteen_wrong_ones(): void
    {
        $this->makeCode()->assertOk();
        $user = $this->makeUser();
        $quote = fn (string $code) => $this->actingAs($user)->postJson('/events/'.$this->event->uid.'/pay-quote', $this->me(['code' => $code]))->assertOk()->json('data.code');

        // The same wrong code again (e.g. other fields changed with it in the box) counts once.
        foreach (range(1, 5) as $i) {
            $this->assertFalse($quote('GUESS1')['ok']);
        }
        foreach (range(2, 14) as $i) {
            $this->assertFalse($quote('GUESS'.$i)['ok']);
        }
        // One sent to register counts too: that makes fifteen.
        $this->registerAs($user, ['code' => 'GUESS15'])->assertStatus(422)->assertJsonPath('errors.code.0', 'This code is not valid.');

        // Now even the right one waits, with the total worked out without it, and registering with it is refused.
        $this->assertEquals(['code' => 'SPEAKER', 'ok' => false, 'message' => 'Too many codes tried. Please try again in 10 minutes.'], $quote('speaker'));
        $this->registerAs($user, ['code' => 'SPEAKER'])->assertStatus(422)->assertJsonPath('errors.code.0', 'Too many codes tried. Please try again in 10 minutes.');
        $this->assertSame(0, EventRegistration::query()->count());

        // Someone else isn't held up; and after the wait, they may try again.
        $this->assertTrue($this->actingAs($this->makeUser())->postJson('/events/'.$this->event->uid.'/pay-quote', $this->me(['code' => 'SPEAKER']))->json('data.code.ok'));
        $this->travel(11)->minutes();
        $this->assertTrue($quote('SPEAKER')['ok']);
        $this->registerAs($user, ['code' => 'SPEAKER'])->assertOk();
    }

    public function test_changing_the_registration_keeps_the_code(): void
    {
        $this->makeCode(['code' => 'HALF', 'what' => 'percent', 'percent' => 50, 'max_uses' => 2])->assertOk();
        $user = $this->makeUser();
        $this->registerAs($user, ['code' => 'HALF', 'guests' => [$this->guest('Bina')]])->assertOk();
        $order = EventRegistration::query()->sole()->order;
        $this->assertSame('600.00', $order->total);

        // Filled in on the form; its own uses don't count against it.
        $this->get('/events/'.$this->event->uid.'?change=1')->assertOk()->assertSee('HALF');
        $url = '/events/'.$this->event->uid;
        $this->assertEquals(600, $this->postJson($url.'/pay-quote', $this->me(['code' => 'HALF', 'guests' => [$this->guest('Bina')]]))->json('data.total'));
        $this->postJson($url.'/pay-register/change', $this->me(['code' => 'HALF']))->assertOk();
        $this->assertSame(['300.00', 'HALF'], [$order->fresh()->total, $order->fresh()->discount_code]);
        // Taken off.
        $this->postJson($url.'/pay-register/change', $this->me(['code' => '']))->assertOk();
        $this->assertSame(['600.00', null], [$order->fresh()->total, $order->fresh()->discount_code]);
    }

    public function test_from_the_apps(): void
    {
        $this->makeCode()->assertOk();
        auth()->forgetGuards();
        Sanctum::actingAs($this->makeUser());
        $fields = $this->getJson(self::API.$this->event->uid.'/registration')->assertOk()->json('response_schema.data.form.fields');
        $this->assertContains('code', array_column($fields, 'id'));
        $this->postJson(self::API.$this->event->uid.'/quote', $this->me(['code' => 'SPEAKER']))->assertOk()
            ->assertJsonPath('response_schema.data.code.ok', true)->assertJsonPath('response_schema.data.total', 0);
        $this->postJson(self::API.$this->event->uid.'/register', $this->me(['code' => 'WRONG']))->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');
        $this->postJson(self::API.$this->event->uid.'/register', $this->me(['code' => 'SPEAKER']))->assertOk()
            ->assertJsonPath('response_schema.data.status', EventRegistration::STATUS_REGISTERED)->assertJsonPath('response_schema.data.to_pay', false);
    }

    public function test_organisers_make_and_change_codes(): void
    {
        $this->makeCode(['code' => 'two words'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->makeCode(['what' => 'percent'])->assertStatus(422)->assertJsonValidationErrors('percent');
        $this->makeCode(['what' => 'fixed', 'amount' => 0])->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->makeCode(['ticket' => '999999'])->assertStatus(422)->assertJsonValidationErrors('ticket');
        $tickets = $this->getJson('/events/manage/'.$this->event->uid.'/codes/tickets')->assertOk()->json('data');
        $this->assertSame(['Every ticket of this event', 'Standard', 'Child'], array_column($tickets, 'label'));

        $this->makeCode(['code' => 'child-free', 'name' => 'Children', 'ticket' => $tickets[2]['value'], 'max_uses' => 10])->assertOk();
        $this->makeCode(['code' => 'CHILD-FREE'])->assertStatus(422)->assertJsonValidationErrors('code');
        $code = ProductDiscount::query()->sole();
        $this->assertSame(['CHILD-FREE', 'event', $this->event->id, $this->club->id], [$code->code, $code->ref_type, (int) $code->ref_id, (int) $code->organisation_id]);

        $this->get('/events/manage/'.$this->event->uid.'/codes')->assertOk()->assertSee('Free passes and codes');
        $this->assertNotNull(DB::table('table_schemas')->where('slug', EventTables::CODES)->value('uid'));
        $row = $this->getJson('/events/manage/'.$this->event->uid.'/codes/data?sort=name&search=child')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['Children', 'CHILD-FREE', 'Free pass', 'Child', '0 of 10', 'On'], [$row['name'], $row['code'], $row['what_label'], $row['ticket_label'], $row['used_label'], $row['status_label']]);

        // Only the child is free.
        $this->registerAs($this->makeUser(), ['code' => 'CHILD-FREE', 'guests' => [$this->guest('Tara', 'child')]])->assertOk();
        $this->assertSame('600.00', EventRegistration::query()->sole()->order->total);

        // Changed: ₹100 off, off.
        $this->actingAs($this->admin)->putJson('/events/manage/codes/'.$code->uid, ['name' => 'Kids', 'what' => 'fixed', 'amount' => 100, 'status' => 'inactive', 'code' => 'HACKED'])->assertOk();
        $row = $this->getJson('/events/manage/'.$this->event->uid.'/codes/data/'.$code->uid)->assertOk()->json('response_schema.data');
        $this->assertSame(['Kids', 'CHILD-FREE', '₹100 off', '100', '1', 'Off'], [$row['name'], $row['code'], $row['what_label'], $row['amount'], $row['used_label'], $row['status_label']]);
    }

    public function test_only_the_event_s_organisers(): void
    {
        $this->makeCode()->assertOk();
        $code = ProductDiscount::query()->sole();
        $stranger = $this->memberOf($this->makeOrganisation('Beta'), 'admin');
        $this->actingAs($stranger);
        $this->get('/events/manage/'.$this->event->uid.'/codes')->assertNotFound();
        $this->getJson('/events/manage/'.$this->event->uid.'/codes/data')->assertNotFound();
        $this->postJson('/events/manage/'.$this->event->uid.'/codes', ['name' => 'X', 'code' => 'X', 'what' => 'free'])->assertNotFound();
        $this->putJson('/events/manage/codes/'.$code->uid, ['name' => 'X', 'what' => 'free', 'status' => 'active'])->assertNotFound();
        $this->actingAs($this->memberOf($this->club))->getJson('/events/manage/'.$this->event->uid.'/codes/data')->assertForbidden();

        // A code of the organisation that isn't an event's can't be changed here.
        $plain = ProductDiscount::create(['organisation_id' => $this->club->id, 'name' => 'Plain', 'kind' => 'percent', 'value' => 10, 'code' => 'PLAIN', 'status' => 'active']);
        $this->actingAs($this->admin)->putJson('/events/manage/codes/'.$plain->uid, ['name' => 'X', 'what' => 'free', 'status' => 'active'])->assertNotFound();
        // A free event has none.
        $free = $this->makeEvent($this->club);
        $this->get('/events/manage/'.$free->uid.'/codes')->assertNotFound();
    }

    public function test_the_links_and_the_forms(): void
    {
        $this->actingAs($this->admin);
        $links = (string) $this->get('/events/manage/'.$this->event->uid.'/links')->assertOk()->assertSee('/events/manage/'.$this->event->uid.'/codes')->getContent();
        // Each in a new tab.
        $this->assertSame(substr_count($links, '<a '), substr_count($links, 'target="_blank"'));
        $this->get('/events/manage/'.$this->event->uid.'/attendees')->assertOk()->assertSee('Free passes and codes');
        EventForms::syncAll();
        $this->assertSame(['name', 'code', 'what', 'percent', 'amount', 'ticket', 'max_uses', 'max_uses_per_user', 'valid_until'], $this->fieldIds(EventForms::CODE_ADD));
        $this->assertSame(['name', 'what', 'percent', 'amount', 'max_uses', 'max_uses_per_user', 'valid_until', 'status'], $this->fieldIds(EventForms::CODE));
        // The page shows the form.
        $this->get('/events/manage/'.$this->event->uid.'/codes')->assertOk()->assertSee('Add a code');
    }
}
