<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Carbon;
use Iquesters\Commerce\Events\OrderStatusChanged;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventPlace;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Support\EventBooking;
use Iquesters\Event\Support\EventPaidRegistrar;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;

/**
 * The time to book (setting booking_minutes): one clock from the first seat chosen through the
 * details and the payment, only where places are limited. Not paid in time: cancelled, seats free.
 * Until payment details are sent the person may change or cancel, also after "Continue to payment".
 */
class EventBookingTimeTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function minutes(int $minutes): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_minutes' => $minutes]);
    }

    /** Stalls: rows A and B with 4 seats. */
    private function seatedEvent(): array
    {
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Town Hall', 'city' => 'Kolkata', 'status' => 'active',
            'zones' => [['name' => 'Stalls', 'gate' => 'Gate 1', 'kind' => 'numbered', 'rows' => 'A-B: 4']],
        ])->assertCreated();
        $venue = EventVenue::query()->with('zones')->sole();
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => 'Concert', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Town Hall', 'registration_open' => true, 'is_paid' => true,
            'features' => ['venue'], 'venue_id' => $venue->id,
            'tickets' => [['name' => 'Stalls', 'price' => 800, 'for' => 'everyone', 'zone' => $venue->zones[0]->uid]],
        ])->assertCreated();

        return [Event::query()->sole(), $venue->zones[0]->uid];
    }

    private function plainEvent(array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Talk', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Library', 'registration_open' => true, 'is_paid' => true,
            'tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']],
        ])->assertCreated();

        return Event::query()->latest('id')->first();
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

    private function hold($user, Event $event, array $seats): array
    {
        return $this->data($this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/seats/hold', ['seats' => $seats])->assertOk());
    }

    private function register($user, Event $event, array $data)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $data);
    }

    private static function minute(Carbon|string|null $at): ?string
    {
        return $at === null ? null : Carbon::parse($at)->utc()->format('Y-m-d H:i');
    }

    public function test_no_clock_when_the_setting_is_off_or_places_are_unlimited(): void
    {
        // Off (the default): seats are kept 10 minutes while choosing, a registration has no time to pay.
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->assertSame(10, $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'))['hold_minutes']);
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);
        $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/1"]]))->assertOk();
        $this->assertNull(EventRegistration::query()->sole()->pay_by);
        $this->assertNull(Order::query()->sole()->pay_by);

        // On, but no seats and no places limit: nothing can run out, so no clock.
        $this->minutes(25);
        $talk = $this->plainEvent();
        $this->register($this->makeUser(), $talk, $this->people(0, ['email' => 'priya@example.test']))->assertOk();
        $this->assertNull(EventRegistration::query()->where('event_id', $talk->id)->sole()->pay_by);
    }

    public function test_one_clock_from_the_first_seat_through_details_and_payment_then_the_seats_go(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->assertSame(25, $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'))['hold_minutes']);

        // The clock starts at the first seat; ten minutes on the details don't start it again.
        $start = now();
        $held = $this->hold($rahul, $event, ["{$stalls}/A/1", "{$stalls}/A/2"]);
        $this->assertSame(self::minute($start->copy()->addMinutes(25)), self::minute($held['until']));
        $this->travel(10)->minutes();
        $this->register($rahul, $event, $this->people(1, ['seats' => ["{$stalls}/A/1", "{$stalls}/A/2"]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $order = Order::query()->sole();
        $this->assertSame(self::minute($start->copy()->addMinutes(25)), self::minute($registration->pay_by));
        $this->assertSame(self::minute($registration->pay_by), self::minute($order->pay_by));

        // My events and the pay page say until when.
        $card = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid));
        $this->assertSame(self::minute($registration->pay_by), self::minute($card['pay_by']));

        // Still in time: the job leaves it.
        $this->travel(14)->minutes();
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $this->assertSame(EventRegistration::STATUS_AWAITING_PAYMENT, $registration->fresh()->status);

        // Time up: the order can't be paid any more, and the job cancels it; the seats are free.
        $this->travel(2)->minutes();
        $this->assertFalse($order->fresh()->isPayable());
        $this->assertStringContainsString("Time's up!", $order->fresh()->notPayableReason());
        $this->assertStringContainsString($order->reference, $order->fresh()->notPayableReason());
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $registration->refresh();
        $this->assertSame([EventRegistration::STATUS_CANCELLED, EventBooking::NOT_PAID_IN_TIME], [$registration->status, $registration->cancel_reason]);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
        $card = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid));
        $this->assertSame([EventRegistration::STATUS_CANCELLED, 'Not paid in time', null], [$card['status'], $card['cancel_reason'], $card['pay_by']]);
        $this->assertSame(EventBooking::TIME_UP_NOTE, $card['cancel_note']);
        // The event page says the booking expired (not just Register again); others see nothing.
        $page = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/public/events/'.$event->uid));
        $this->assertSame([EventBooking::TIME_UP_NOTE, null, null], [$page['my_expired_note'], $page['my_registration_uid'], $page['my_pay_by']]);

        // Someone else can have A1 now.
        $priya = $this->makeUser();
        $this->assertSame([], $this->hold($priya, $event, ["{$stalls}/A/1"])['taken']);
    }

    public function test_seats_go_as_soon_as_someone_opens_the_map_even_before_the_job_runs(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/3"]);
        $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/3"]]))->assertOk();

        $this->travel(26)->minutes();
        $map = $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats'));
        $this->assertSame([], $map['zones'][0]['rows'][0]['taken']);
        $this->assertSame(EventRegistration::STATUS_CANCELLED, EventRegistration::query()->sole()->status);
    }

    public function test_registering_after_the_time_ran_out_asks_to_choose_the_seats_again(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);

        $this->travel(26)->minutes();
        $response = $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/1"]]))->assertStatus(422);
        $this->assertSame(EventBooking::SEATS_TIME_UP, (string) $response->json('message'));
        $this->assertSame(0, EventRegistration::query()->count());
    }

    public function test_an_old_hold_from_an_earlier_visit_does_not_stop_registering_without_seats(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);

        $this->travel(1)->days();
        $this->register($rahul, $event, $this->people(0))->assertOk();
        $this->assertSame(1, EventRegistration::query()->count());
    }

    public function test_a_places_limit_without_seats_starts_the_clock_when_the_details_are_saved(): void
    {
        $this->minutes(25);
        $talk = $this->plainEvent(['limit_places' => true, 'capacity' => 5]);
        $this->register($this->makeUser(), $talk, $this->people(1))->assertOk();
        $registration = EventRegistration::query()->sole();
        $this->assertSame(self::minute(now()->addMinutes(25)), self::minute($registration->pay_by));
        $this->assertSame(3, $talk->fresh()->seatsLeft());

        // Not paid in time: the places are free again.
        $this->travel(26)->minutes();
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $this->assertSame(5, $talk->fresh()->seatsLeft());
    }

    public function test_until_payment_details_are_sent_they_may_change_or_cancel_even_after_continue_to_payment(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);
        $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/1"]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $order = Order::query()->sole();

        // "Continue to payment", nothing sent yet: change and cancel are still offered.
        app(OrderService::class)->startPayment($order, $rahul->id);
        $actions = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid))['actions'];
        $this->assertSame([true, true], [$actions['may_change'], $actions['may_cancel']]);

        // A second seat for a guest: the order opens again with the new total; the clock carries on.
        $payBy = self::minute($registration->pay_by);
        $this->hold($rahul, $event, ["{$stalls}/A/1", "{$stalls}/A/2"]);
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/change', $this->people(1, ['seats' => ["{$stalls}/A/1", "{$stalls}/A/2"]]))->assertOk();
        $order->refresh();
        $this->assertSame(['1600.00', null], [$order->total, $order->payment_started_at]);
        $this->assertSame($payBy, self::minute($registration->fresh()->pay_by));
        $this->assertSame(2, EventPlace::query()->where('registration_id', $registration->id)->count());

        // On to pay again, then cancel: allowed (nothing was sent), the seats are free.
        app(OrderService::class)->startPayment($order, $rahul->id);
        $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/cancel')->assertOk();
        $this->assertSame(EventRegistration::STATUS_CANCELLED, $registration->fresh()->status);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
    }

    public function test_payment_details_sent_in_time_stop_the_clock_and_a_payment_turned_down_gives_a_new_time(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);
        $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/1"]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        $order = Order::query()->sole();

        // Details sent (being checked): no more changing or cancelling here, and no clock.
        app(OrderService::class)->startPayment($order, $rahul->id);
        app(OrderService::class)->markUnderReview($order->fresh(), 'UTR 123456789012', $rahul->id);
        $registration->refresh();
        $this->assertSame([EventRegistration::STATUS_UNDER_REVIEW, null], [$registration->status, $registration->pay_by]);
        $actions = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid))['actions'];
        $this->assertSame([false, false], [$actions['may_change'], $actions['may_cancel']]);
        $refused = $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/cancel')->assertStatus(422);
        $this->assertStringContainsString('payment details were sent', (string) $refused->json('message'));

        // An hour later it's still theirs: the organisers check it whenever they can.
        $this->travel(60)->minutes();
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $this->assertSame(EventRegistration::STATUS_UNDER_REVIEW, $registration->fresh()->status);

        // Turned down: a new time to pay, on the registration and the order.
        app(OrderService::class)->reject($order->fresh(), 'Wrong transaction ID', $this->admin->id);
        $registration->refresh();
        $this->assertSame(EventRegistration::STATUS_AWAITING_PAYMENT, $registration->status);
        $this->assertSame(self::minute(now()->addMinutes(25)), self::minute($registration->pay_by));
        $this->assertSame(self::minute($registration->pay_by), self::minute($order->fresh()->pay_by));
        $this->assertTrue($order->fresh()->isPayable());

        // Not paid again in that time: it runs out too, and the seat is free.
        $this->travel(26)->minutes();
        $this->assertFalse($order->fresh()->isPayable());
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $this->assertSame([EventRegistration::STATUS_CANCELLED, Order::STATUS_CANCELLED], [$registration->fresh()->status, $order->fresh()->status]);
        $this->assertSame(0, EventPlace::query()->where('registration_id', $registration->id)->count());
    }

    public function test_a_payment_sent_while_the_late_bookings_are_being_cancelled_keeps_the_booking(): void
    {
        $this->minutes(25);
        [$event, $stalls] = $this->seatedEvent();
        $orders = [];
        foreach (['Rahul' => 1, 'Priya' => 2, 'Amit' => 3] as $name => $seat) {
            $user = $this->makeUser();
            $this->hold($user, $event, ["{$stalls}/A/{$seat}"]);
            $this->register($user, $event, $this->people(0, ['seats' => ["{$stalls}/A/{$seat}"]]))->assertOk();
            $orders[$name] = Order::query()->latest('id')->first();
        }
        $registration = fn (string $name) => EventRegistration::query()->where('order_id', $orders[$name]->id)->sole();
        $amit = $registration('Amit')->load('order', 'event');
        $this->travel(26)->minutes();

        // While Rahul's is cancelled, Priya's payment details come in: hers was loaded with his.
        \Illuminate\Support\Facades\Event::listen(OrderStatusChanged::class, function (OrderStatusChanged $changed) use ($orders) {
            if ($changed->order->id === $orders['Rahul']->id && $changed->to === Order::STATUS_CANCELLED) {
                foreach (['Priya', 'Amit'] as $name) {
                    app(OrderService::class)->markUnderReview($orders[$name]->fresh(), 'UTR 123456789012');
                }
            }
        });
        $this->artisan('event:expire-bookings')->assertSuccessful();

        $this->assertSame([EventRegistration::STATUS_CANCELLED, Order::STATUS_CANCELLED], [$registration('Rahul')->status, $orders['Rahul']->fresh()->status]);
        $this->assertSame([EventRegistration::STATUS_UNDER_REVIEW, Order::STATUS_UNDER_REVIEW], [$registration('Priya')->status, $orders['Priya']->fresh()->status]);
        $this->assertSame(1, EventPlace::query()->where('registration_id', $registration('Priya')->id)->count());

        // Even later, in the last moment before cancelling: Amit's was read as not paid.
        $this->assertSame(Order::STATUS_AWAITING_PAYMENT, $amit->order->status);
        $this->assertFalse(app(EventPaidRegistrar::class)->cancel($amit, null, EventBooking::NOT_PAID_IN_TIME, admin: true));
        $this->assertSame([EventRegistration::STATUS_UNDER_REVIEW, null], [$registration('Amit')->status, $registration('Amit')->cancel_reason]);
        $this->assertSame(1, EventPlace::query()->where('registration_id', $registration('Amit')->id)->count());
    }

    public function test_without_the_time_to_book_continue_to_payment_still_fixes_the_registration(): void
    {
        // Off (as on sites that don't set it): once they go on to pay, no change or cancel here.
        [$event, $stalls] = $this->seatedEvent();
        $rahul = $this->makeUser();
        $this->hold($rahul, $event, ["{$stalls}/A/1"]);
        $this->register($rahul, $event, $this->people(0, ['seats' => ["{$stalls}/A/1"]]))->assertOk();
        $registration = EventRegistration::query()->sole();
        app(OrderService::class)->startPayment(Order::query()->sole(), $rahul->id);

        $actions = $this->data($this->actingAs($rahul, 'sanctum')->getJson('/api/event/v1/me/registrations/'.$registration->uid))['actions'];
        $this->assertSame([false, false], [$actions['may_change'], $actions['may_cancel']]);
        $refused = $this->actingAs($rahul, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/cancel')->assertStatus(422);
        $this->assertStringContainsString('gone on to pay', (string) $refused->json('message'));
        $this->assertSame(EventRegistration::STATUS_AWAITING_PAYMENT, $registration->fresh()->status);
    }

    public function test_the_clock_stands_still_while_a_new_version_goes_live(): void
    {
        $this->freezeSecond();
        $this->minutes(20);
        $event = $this->plainEvent(['capacity' => 5]);
        $this->register($this->makeUser(), $event, $this->people(0));
        $registration = \Iquesters\Event\Models\EventRegistration::query()->sole();

        try {
            \Iquesters\Foundation\Support\Deploying::pause();
            $this->travel(30)->minutes();
            $this->artisan('event:expire-bookings')->assertSuccessful();
            $this->assertSame('awaiting_payment', $registration->fresh()->status);

            \Iquesters\Foundation\Support\Deploying::resume();
            $this->assertSame(20, (int) round(now()->diffInMinutes($registration->fresh()->pay_by)));
            $this->assertTrue($registration->fresh()->pay_by->eq($registration->fresh()->order->pay_by));

            $this->travel(21)->minutes();
            $this->artisan('event:expire-bookings')->assertSuccessful();
            $this->assertSame('cancelled', $registration->fresh()->status);
        } finally {
            @unlink(storage_path('app/deploying'));
        }
    }

    public function test_seats_held_while_registering_keep_their_time_when_a_new_version_goes_live(): void
    {
        $this->freezeSecond();
        $this->minutes(20);
        [$event, $zone] = $this->seatedEvent();
        $buyer = $this->makeUser();
        $this->hold($buyer, $event, ["{$zone}/A/1"]);
        $this->travel(5)->minutes();

        try {
            \Iquesters\Foundation\Support\Deploying::pause();
            $this->travel(60)->minutes();
            $this->assertSame(1, \Iquesters\Event\Models\EventPlace::query()->taken()->count());
            \Iquesters\Foundation\Support\Deploying::resume();
            $this->assertSame(15, (int) round(now()->diffInMinutes(\Iquesters\Event\Models\EventPlace::query()->sole()->held_until)));
        } finally {
            @unlink(storage_path('app/deploying'));
        }
    }
}
