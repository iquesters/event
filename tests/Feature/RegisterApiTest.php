<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\PersonGender;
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

    public function test_relations_and_genders_come_from_master_data_in_the_apps_form_and_its_checks(): void
    {
        $event = $this->paidEvent();
        Sanctum::actingAs($this->makeUser());
        \Iquesters\Foundation\Support\MasterList::seed(EventRegistration::RELATION_LIST, PersonGender::LIST);
        // An admin renames one relation and hides another (Master data).
        $parent = \Iquesters\Foundation\Models\MasterData::query()->where('key', EventRegistration::RELATION_LIST)->where('parent_id', 0)->value('id');
        \Iquesters\Foundation\Models\MasterData::query()->where('parent_id', $parent)->where('key', 'spouse')->update(['value' => 'Husband / wife']);
        \Iquesters\Foundation\Models\MasterData::query()->where('parent_id', $parent)->where('key', 'colleague')->update(['status' => 'inactive']);
        \Iquesters\Foundation\Support\MasterList::forget();

        $fields = collect($this->getJson(self::API.$event->uid.'/registration')->assertOk()->json('response_schema.data.form.fields'));
        $guest = collect($fields->firstWhere('id', 'guests')['fields']);
        $relations = collect($guest->firstWhere('id', 'relation')['options']);
        $this->assertSame('Husband / wife', $relations->firstWhere('value', 'spouse')['label']);
        $this->assertNull($relations->firstWhere('value', 'colleague'));
        // Genders: foundation's list without "Prefer not to say", inside the guest card too.
        $this->assertSame(['male', 'female', 'other'], array_column($fields->firstWhere('id', 'gender')['options'], 'value'));
        $this->assertSame(['male', 'female', 'other'], array_column($guest->firstWhere('id', 'gender')['options'], 'value'));

        $person = ['name' => 'Rahul Sen', 'email' => 'rahul@example.test', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true];
        $this->postJson(self::API.$event->uid.'/register', $person + ['guests' => [['name' => 'Asha Sen', 'relation' => 'colleague', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg']]])
            ->assertStatus(422)->assertJsonValidationErrors('guests.0.relation', 'response_schema.errors');
        $this->postJson(self::API.$event->uid.'/register', ['gender' => PersonGender::NOT_SAID] + $person)
            ->assertStatus(422)->assertJsonValidationErrors('gender', 'response_schema.errors');
        $this->postJson(self::API.$event->uid.'/register', $person + ['guests' => [['name' => 'Asha Sen', 'relation' => 'spouse', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg']]])->assertOk();
        // The order line names the relation in the admin's words.
        $registration = EventRegistration::query()->with('order.lines')->sole();
        $this->assertContains('Husband / wife', $registration->order->lines->map(fn ($line) => $line->meta['relation'] ?? null)->all());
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

    /** Where user-management keeps it, as a list here. */
    private function genderStore(): \ArrayObject
    {
        $kept = new \ArrayObject;
        PersonGender::storedUsing(fn (object $u) => $kept[$u->id] ?? null, function (object $u, string $g) use ($kept) {
            $kept[$u->id] = $g;
        });
        $this->beforeApplicationDestroyed(fn () => PersonGender::storedUsing(null, null));

        return $kept;
    }

    public function test_their_own_gender_is_saved_when_ticked_and_filled_in_next_time(): void
    {
        $kept = $this->genderStore();
        [$first, $second, $third] = [$this->paidEvent(), $this->paidEvent(), $this->paidEvent()];
        Sanctum::actingAs($me = $this->makeUser());
        $person = ['name' => 'Asha Sen', 'email' => 'asha@example.test', 'phone_code' => '+91', 'phone' => '9800000001', 'gender' => 'female', 'meal' => 'veg', 'accept_terms' => true,
            'guests' => [['name' => 'Rahul Sen', 'relation' => 'spouse', 'gender' => 'male', 'age_group' => 'adult', 'meal' => 'veg']]];

        $form = $this->getJson(self::API.$first->uid.'/registration')->assertOk()
            ->assertJsonPath('response_schema.data.values.ask_gender', true)
            ->assertJsonMissingPath('response_schema.data.values.gender')->json('response_schema.data.form.fields');
        $ids = array_column($form, 'id');
        $this->assertSame(['gender', 'ask_gender', 'save_gender'], array_slice($ids, array_search('gender', $ids, true), 3));
        $guest = collect($form)->firstWhere('id', 'guests');
        $this->assertNotContains('save_gender', array_column($guest['fields'], 'id'), 'never a guest\'s');

        // Not ticked: registered, nothing kept.
        $this->postJson(self::API.$first->uid.'/register', $person)->assertOk();
        $this->assertCount(0, $kept);

        // Ticked, but the form is refused: nothing kept either.
        $this->postJson(self::API.$second->uid.'/register', ['save_gender' => true, 'name' => ''] + $person)->assertStatus(422);
        $this->assertCount(0, $kept);
        $this->postJson(self::API.$second->uid.'/register', ['save_gender' => true] + $person)->assertOk();
        $this->assertSame([$me->id => 'female'], $kept->getArrayCopy());

        $this->getJson(self::API.$third->uid.'/registration')->assertOk()
            ->assertJsonPath('response_schema.data.values.gender', 'female')
            ->assertJsonMissingPath('response_schema.data.values.ask_gender');
        // An admin adds someone else, or a booking is changed: not asked.
        $this->assertNotContains('save_gender', array_column(\Iquesters\Event\Support\EventForms::paidRegistration($third, true)['fields'], 'id'));
        $this->assertNotContains('save_gender', array_column(\Iquesters\Event\Support\EventForms::paidChange($third)['fields'], 'id'));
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
