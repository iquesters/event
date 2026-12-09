<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** Registering from an app: /api/event/v1/me/events/{uid}/registration, quote, register. */
class RegisterApiTest extends TestCase
{
    private const API = '/api/event/v1/me/events/';

    private function paidEvent(): Event
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $this->actingAs($admin)->postJson('/events/manage', [
            'organisation_id' => $organisation->id,
            'title' => 'Alumni Meet',
            'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'),
            'status' => 'published',
            'visibility' => 'public',
            'venue' => 'School auditorium',
            'registration_open' => true,
            'is_paid' => true,
            'tickets' => [
                ['name' => 'Guest pass', 'price' => 600, 'for' => 'adults'],
                ['name' => 'Child', 'price' => 0, 'for' => 'children'],
            ],
        ])->assertCreated();
        auth()->forgetGuards();

        return Event::query()->latest('id')->firstOrFail();
    }

    public function test_signed_out_is_refused(): void
    {
        $event = $this->makeEvent($this->makeOrganisation(), ['visibility' => 'public']);
        $this->getJson(self::API.$event->uid.'/registration')->assertUnauthorized();
        $this->postJson(self::API.$event->uid.'/register')->assertUnauthorized();
    }

    public function test_a_free_event_registers_from_the_app(): void
    {
        $event = $this->makeEvent($this->makeOrganisation(), ['visibility' => 'public', 'registration_open' => true, 'starts_at' => now()->addWeek()]);
        Sanctum::actingAs($me = $this->makeUser());

        $this->getJson(self::API.$event->uid.'/registration')->assertOk()
            ->assertJsonPath('response_schema.data.kind', 'free')
            ->assertJsonPath('response_schema.data.may_register', true)
            ->assertJsonPath('response_schema.data.form.fields.0.id', 'guests')
            ->assertJsonPath('response_schema.data.registration', null);

        $uid = $this->postJson(self::API.$event->uid.'/register', ['guests' => 2, 'note' => 'Veg'])->assertOk()
            ->assertJsonPath('response_schema.data.status', EventRegistration::STATUS_REGISTERED)
            ->assertJsonPath('response_schema.data.to_pay', false)
            ->json('response_schema.data.uid');
        $this->assertSame(2, (int) EventRegistration::query()->where('uid', $uid)->value('guests'));

        // Again: where they stand, not a second registration.
        $this->getJson(self::API.$event->uid.'/registration')->assertJsonPath('response_schema.data.may_register', false)
            ->assertJsonPath('response_schema.data.registration.uid', $uid);
        $this->postJson(self::API.$event->uid.'/register')->assertOk()->assertJsonPath('response_schema.data.uid', $uid);
        $this->assertSame(1, EventRegistration::query()->where('event_id', $event->id)->where('user_id', $me->id)->count());
    }

    public function test_a_paid_event_gives_the_form_the_total_and_an_order_to_pay(): void
    {
        $event = $this->paidEvent();
        Sanctum::actingAs($this->makeUser());

        $form = $this->getJson(self::API.$event->uid.'/registration')->assertOk()
            ->assertJsonPath('response_schema.data.kind', 'paid')
            ->assertJsonPath('response_schema.data.may_register', true)
            ->json('response_schema.data');
        $ids = array_column($form['form']['fields'], 'id');
        foreach (['name', 'email', 'phone', 'gender', 'meal', 'guests', 'accept_terms'] as $id) {
            $this->assertContains($id, $ids);
        }
        $this->assertArrayHasKey('email', $form['values']);

        $person = ['name' => 'Rahul Sen', 'email' => 'rahul@example.test', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'male', 'meal' => 'veg'];
        $guest = ['name' => 'Asha Sen', 'relation' => 'spouse', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg'];
        $this->postJson(self::API.$event->uid.'/quote', $person + ['guests' => [$guest]])->assertOk()
            ->assertJsonPath('response_schema.data.total', 1200);

        // A missing field: the API's errors, under the guest's own field.
        $this->postJson(self::API.$event->uid.'/register', $person + ['guests' => [['name' => 'Asha Sen']], 'accept_terms' => true])
            ->assertStatus(422)->assertJsonValidationErrors('guests.0.relation', 'response_schema.errors');

        $data = $this->postJson(self::API.$event->uid.'/register', $person + ['guests' => [$guest], 'accept_terms' => true])->assertOk()
            ->assertJsonPath('response_schema.data.status', EventRegistration::STATUS_AWAITING_PAYMENT)
            ->assertJsonPath('response_schema.data.to_pay', true)
            ->json('response_schema.data');
        $this->assertNotNull($data['order_uid']);
        $this->assertSame(1, (int) EventRegistration::query()->where('uid', $data['uid'])->value('guests'));
    }

    public function test_members_only_and_closed_events(): void
    {
        $organisation = $this->makeOrganisation();
        $members = $this->makeEvent($organisation, ['visibility' => 'members', 'registration_open' => true, 'starts_at' => now()->addWeek()]);
        $closed = $this->makeEvent($organisation, ['visibility' => 'public', 'registration_open' => false, 'starts_at' => now()->addWeek()]);
        Sanctum::actingAs($this->makeUser());

        // A members-only event looks missing to someone outside the organisation.
        $this->getJson(self::API.$members->uid.'/registration')->assertNotFound();
        $this->postJson(self::API.$members->uid.'/register')->assertNotFound();

        $this->getJson(self::API.$closed->uid.'/registration')->assertOk()
            ->assertJsonPath('response_schema.data.may_register', false);
        $this->postJson(self::API.$closed->uid.'/register')->assertStatus(422);
    }
}
