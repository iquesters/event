<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Models\Product;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventMeals;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/**
 * Food at an event (EventMeals): none, included, or paid (its own product and order line);
 * a free event asks how many veg and non-veg meals.
 */
class EventMealsTest extends TestCase
{
    private function paidEvent(Organisation $organisation, $admin, array $meal): Event
    {
        $this->actingAs($admin)->postJson('/events/manage', $meal + [
            'organisation_id' => $organisation->id,
            'title' => 'Winter Meet',
            'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'),
            'status' => 'published',
            'visibility' => 'members',
            'venue' => 'School hall',
            'registration_open' => true,
            'is_paid' => true,
            'tickets' => [['name' => 'Guest pass', 'price' => 600, 'for' => 'everyone']],
        ])->assertCreated();

        return Event::query()->latest('id')->firstOrFail();
    }

    private function register(Event $event, $user, array $data)
    {
        return $this->actingAs($user)->postJson('/events/'.$event->uid.'/pay-register', $data + [
            'name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'accept_terms' => true,
        ]);
    }

    public function test_a_paid_meal_is_its_own_product_and_line_and_switching_it_off_stops_selling_it(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $event = $this->paidEvent($organisation, $admin, ['meal_mode' => 'paid', 'meal_price' => 150, 'meal_required' => false]);

        // The event's columns, and its meal in commerce.
        $this->assertSame(['paid', 150.0, false], [$event->meal_mode, (float) $event->meal_price, (bool) $event->meal_required]);
        $product = Product::query()->findOrFail($event->meal_product_id);
        $this->assertSame(['Winter Meet: Meal', 150.0, Product::STATUS_ACTIVE, EventMeals::REF_TYPE], [$product->name, (float) $product->price, $product->status, $product->ref_type]);
        $this->assertSame(['mode' => 'paid', 'price' => 150.0, 'required' => false, 'label' => 'Meal', 'note' => 'Veg or non-veg, if you want one'],
            array_diff_key(EventMeals::describe($event), ['nothing' => 1]));

        // Optional: one guest takes none; only the meals taken are paid for.
        $member = $this->memberOf($organisation);
        $this->register($event, $member, ['meal' => 'veg', 'guests' => [
            ['name' => 'Priya Sen', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'female', 'age_group' => 'adult', 'meal' => EventMeals::NONE],
            ['name' => 'Amit Sen', 'relation' => array_key_first(EventRegistration::RELATIONS), 'gender' => 'male', 'age_group' => 'adult', 'meal' => 'non_veg'],
        ]])->assertOk();
        $registration = EventRegistration::query()->with('order.lines')->sole();
        $meals = $registration->order->lines->where('product_id', $product->id);
        $this->assertCount(2, $meals);
        $this->assertSame(600 * 3 + 150 * 2, (int) $registration->order->total);
        $this->assertSame(['veg', null, 'non_veg'], array_column($registration->peopleList(), 'meal'));
        $this->assertSame([150.0, null, 150.0], array_map(fn ($p) => isset($p['meal_price']) ? (float) $p['meal_price'] : null, $registration->peopleList()));

        // No food any more: the product is off sale, the price kept for another time.
        $this->actingAs($admin)->putJson('/events/manage/'.$event->uid, ['meal_mode' => 'off'] + $this->sameEvent($event))->assertOk();
        $this->assertSame(Product::STATUS_INACTIVE, $product->fresh()->status);
        $this->assertSame(['off', 150.0], [$event->fresh()->meal_mode, (float) $event->fresh()->meal_price]);
        $this->assertNull(EventMeals::describe($event->fresh()));
    }

    public function test_a_required_meal_has_no_no_meal_choice_except_for_an_admin(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->paidEvent($organisation, $this->memberOf($organisation, 'admin'), ['meal_mode' => 'paid', 'meal_price' => 200, 'meal_required' => true]);

        $this->assertSame(['veg', 'non_veg'], EventMeals::values($event));
        $this->assertSame(['veg', 'non_veg', EventMeals::NONE], EventMeals::values($event, true));
        $this->assertSame('Meal (₹200)', EventMeals::field($event)['label']);
        $this->register($event, $this->memberOf($organisation), ['meal' => EventMeals::NONE])->assertStatus(422)->assertJsonValidationErrors('meal');
    }

    public function test_a_paid_meal_needs_its_price(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $this->actingAs($admin)->postJson('/events/manage', [
            'organisation_id' => $organisation->id, 'title' => 'Picnic', 'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'), 'status' => 'published',
            'visibility' => 'members', 'venue' => 'Park', 'is_paid' => true, 'tickets' => [['name' => 'Pass', 'price' => 100, 'for' => 'everyone']],
            'meal_mode' => 'paid',
        ])->assertStatus(422)->assertJsonValidationErrors('meal_price');
    }

    public function test_online_people_are_never_asked_and_old_events_keep_asking(): void
    {
        $organisation = $this->makeOrganisation();
        // Online: no food, whatever was chosen.
        $online = $this->makeEvent($organisation, ['location_type' => Event::LOCATION_ONLINE, 'meal_mode' => 'included']);
        $this->assertFalse(EventMeals::asked($online));
        $this->assertSame(['meal_mode' => 'off'], EventMeals::fromInput(['location_type' => Event::LOCATION_ONLINE, 'meal_mode' => 'paid', 'meal_price' => 100]));
        // From before this setting (meal_mode empty): a paid event asked, a free one didn't.
        $this->assertSame('included', EventMeals::of($this->makeEvent($organisation, ['is_paid' => true]))['mode']);
        $this->assertSame('off', EventMeals::of($this->makeEvent($organisation))['mode']);
    }

    public function test_a_free_event_asks_how_many_veg_and_non_veg_meals(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['meal_mode' => 'included', 'venue' => 'Hall', 'location_type' => Event::LOCATION_IN_PERSON]);
        $member = $this->memberOf($organisation);

        // Two people, one meal: not enough.
        $this->actingAs($member)->postJson('/events/'.$event->uid.'/register', ['guests' => 1, 'veg' => 1, 'non_veg' => 0])
            ->assertStatus(422)->assertJsonPath('errors.veg.0', 'You are 2 people: the veg and non-veg meals together should be 2.');
        $this->actingAs($member)->postJson('/events/'.$event->uid.'/register', ['guests' => 1, 'veg' => 1, 'non_veg' => 1])->assertOk();
        $registration = EventRegistration::query()->sole();
        $this->assertSame([1, 1], [(int) $registration->veg, (int) $registration->non_veg]);
        $this->assertTrue(EventMeals::shown($event, $registration));
    }

    /** What the edit page sends back unchanged. */
    private function sameEvent(Event $event): array
    {
        return [
            'organisation_id' => $event->organisation_id, 'title' => $event->title, 'starts_at' => $event->localStart()->format('Y-m-d\TH:i'),
            'status' => $event->status, 'visibility' => $event->visibility, 'venue' => $event->venue, 'registration_open' => true, 'is_paid' => true,
            'tickets' => array_map(fn ($t) => ['product_id' => $t['product_id'], 'name' => $t['name'], 'price' => $t['price'], 'for' => $t['for']],
                \Iquesters\Event\Support\EventProducts::ticketRows($event)),
        ];
    }
}
