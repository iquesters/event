<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Commerce\Services\OrderService;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\TestCase;

/** Crew are users like any other: they register and pay for themselves and others, also at the event they help at. */
class EventCrewTicketTest extends TestCase
{
    use WithCrew;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
    }

    private function paidEvent(string $title): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => $title, 'starts_at' => now()->addMonth()->setTime(10, 0)->format('Y-m-d\TH:i'),
            'status' => 'published', 'visibility' => 'public', 'venue' => 'Hall', 'registration_open' => true, 'is_paid' => true, 'meal_mode' => 'included',
            'tickets' => [['name' => 'Pass', 'price' => 600, 'for' => 'everyone']],
        ])->assertCreated();

        return Event::query()->latest('id')->firstOrFail();
    }

    private function register(Event $event, $user)
    {
        return $this->actingAs($user)->postJson("/events/{$event->uid}/pay-register", [
            'name' => 'Ravi Kumar', 'phone' => '9800000001', 'email' => 'ravi@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true,
            'guests' => [['name' => 'Mina Kumar', 'gender' => 'female', 'relation' => 'spouse', 'meal' => 'non_veg', 'age_group' => 'adult']],
        ]);
    }

    public function test_they_buy_tickets_with_guests_on_the_same_terms_as_anyone_for_their_own_event_and_another(): void
    {
        $theirs = $this->paidEvent('Annual Meet');
        $another = $this->paidEvent('Winter Fair');
        $ravi = $this->crew($theirs, [EventCrew::CHECK_IN, EventCrew::FOOD]);
        $anyone = $this->makeUser('user');

        foreach ([$theirs, $another] as $event) {
            foreach ([$ravi, $anyone] as $user) {
                $this->register($event, $user)->assertOk();
            }
            [$own, $others] = [$event->registrations()->where('user_id', $ravi->id)->sole(), $event->registrations()->where('user_id', $anyone->id)->sole()];
            // No free pass and no other price: two passes at 600, as for anyone.
            $this->assertSame([1200.0, 1200.0], [(float) $own->order->total, (float) $others->order->total]);
            $this->assertSame([1, EventRegistration::STATUS_AWAITING_PAYMENT], [(int) $own->guests, $own->status]);
        }
        // Being crew counts as nobody coming.
        $this->crew($theirs, [EventCrew::CHECK_IN]);
        $this->assertSame(4, $theirs->seatsTaken());
    }

    public function test_their_own_ticket_is_checked_in_and_gets_its_food_also_by_themselves(): void
    {
        $event = $this->paidEvent('Annual Meet');
        $ravi = $this->crew($event, [EventCrew::CHECK_IN, EventCrew::FOOD]);
        $this->register($event, $ravi)->assertOk();
        $own = $event->registrations()->where('user_id', $ravi->id)->sole();

        // Not paid: nothing, also for crew.
        $this->postJson("/events/manage/{$event->uid}/check-in", ['code' => $own->short_code])->assertStatus(422)->assertJsonPath('response_schema.errors.code', 'not_confirmed');
        app(OrderService::class)->markPaid($own->order);
        $this->assertSame(EventRegistration::STATUS_REGISTERED, $own->fresh()->status);

        $code = $this->getJson('/api/event/v1/me/registrations/'.$own->uid)->assertOk()->json('response_schema.data.short_code');
        $this->postJson("/events/manage/{$event->uid}/check-in", ['code' => $code])->assertOk()->assertJsonPath('response_schema.data.title', '2 people');
        $scan = $this->postJson(self::FOUNDATION.'/entity/store/event_meal_servings?event='.$event->uid, ['code' => $code])->assertCreated()->assertJsonCount(2, 'response_schema.data.people')->json('response_schema.data.uid');
        foreach ([0, 1] as $person) {
            $this->checkIn($own, $person)->assertOk();
            $this->postJson(self::FOUNDATION.'/entity/store/event_meal_serving_items?scan='.$scan, ['person' => $person])->assertCreated();
        }
        // Their ticket and their crew dashboard, side by side.
        $this->get("/events/crew/{$event->uid}")->assertOk()->assertSee('2 of 2 checked in')->assertSee('Veg 1 of 1 given');
    }
}
