<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Notifications\Notifications;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Organisation\Models\Organisation;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The emails of a booking: the please-pay email says until when the places are held (where
 * there's a time to book), "Time's up" when not paid in time, and "cancelled" when someone
 * cancels their own registration (only where the app turns it on: setting email_on_cancel).
 *
 * Each test in its own process: the stand-in notifications module (tests/Fakes) must not stay
 * loaded for the other tests, which run without one.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class EventEmailsTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/FakeNotifications.php';
        parent::setUp();
        Notifications::$sent = [];
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function talk(array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Talk', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Library', 'registration_open' => true, 'is_paid' => true,
            'limit_places' => true, 'capacity' => 5,
            'tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']],
        ])->assertCreated();

        return Event::query()->latest('id')->first();
    }

    private function register($user, Event $event)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', [
            'name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true, 'guests' => [],
        ])->assertOk();
    }

    private function cancel($user, Event $event)
    {
        return $this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/cancel');
    }

    /** @return string[] the types sent so far */
    private function sent(): array
    {
        return array_column(Notifications::$sent, 'type');
    }

    private function last(string $type): array
    {
        return collect(Notifications::$sent)->where('type', $type)->last() ?? [];
    }

    private function bookingMinutes(int $minutes): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_minutes' => $minutes]);
    }

    public function test_the_new_emails_are_offered_to_the_organisers(): void
    {
        $types = NotificationTypes::$types;
        $this->assertArrayHasKey('event.registration.expired', $types);
        $this->assertArrayHasKey('event.registration.cancelled', $types);
        $this->assertStringContainsString("Time's up!", $types['event.registration.expired']['defaults']['email']['body']);
        $this->assertStringContainsString('{{deadline}}', $types['event.registration.received']['defaults']['email']['body']);
        $this->assertStringContainsString('{{deadline}}', $types['event.registration.updated']['defaults']['email']['body']);
    }

    public function test_the_please_pay_email_says_until_when_the_places_are_held_only_where_there_is_a_time_to_book(): void
    {
        // No time to book (the default): the email reads as before.
        $this->register($this->makeUser(), $this->talk());
        $this->assertSame(['event.registration.received'], $this->sent());
        $this->assertSame('', $this->last('event.registration.received')['variables']['deadline']);

        // 25 minutes: until when, in the person's time.
        $this->bookingMinutes(25);
        $this->register($this->makeUser(), $this->talk(['title' => 'Second talk']));
        $deadline = $this->last('event.registration.received')['variables']['deadline'];
        $this->assertStringStartsWith('Your places are on hold until **', $deadline);
        $this->assertStringContainsString(now()->addMinutes(25)->utc()->format('g:i A'), $deadline);
    }

    public function test_times_up_email_when_not_paid_in_time(): void
    {
        $this->bookingMinutes(25);
        $event = $this->talk();
        $this->register($this->makeUser(), $event);
        $reference = EventRegistration::query()->sole()->order->reference;

        $this->travel(26)->minutes();
        $this->artisan('event:expire-bookings')->assertSuccessful();

        $email = $this->last('event.registration.expired');
        $this->assertSame('rahul@example.test', $email['recipient']['email']);
        $this->assertSame([$reference, 'Talk', $this->club->id], [$email['variables']['reference'], $email['variables']['event'], $email['organisation']]);
        // Not also the "cancelled as you asked" email.
        $this->assertNotContains('event.registration.cancelled', $this->sent());
    }

    public function test_cancelling_your_own_registration_emails_you_only_where_the_app_turns_it_on(): void
    {
        // Off (the default): nothing, as before.
        $event = $this->talk();
        $rahul = $this->makeUser();
        $this->register($rahul, $event);
        $this->cancel($rahul, $event)->assertOk();
        $this->assertNotContains('event.registration.cancelled', $this->sent());

        // On: paid (not yet paid) and free registrations.
        ConfProvider::from(Module::EVENT)->update(['email_on_cancel' => true]);
        $asha = $this->makeUser();
        $this->register($asha, $event);
        $this->cancel($asha, $event)->assertOk();
        $email = $this->last('event.registration.cancelled');
        $this->assertSame(['rahul@example.test', 'Talk'], [$email['recipient']['email'], $email['variables']['event']]);
        $this->assertArrayNotHasKey('reference', $email['variables']);

        $free = $this->makeEvent($this->club, ['visibility' => 'public', 'registration_open' => true, 'starts_at' => now()->addWeek(), 'title' => 'Free walk']);
        $bina = $this->makeUser();
        $this->actingAs($bina, 'sanctum')->postJson('/api/event/v1/me/events/'.$free->uid.'/register', ['guests' => 1])->assertOk();
        $this->cancel($bina, $free)->assertOk();
        $email = $this->last('event.registration.cancelled');
        $this->assertSame(['Free walk', '2 people', $bina->email], [$email['variables']['event'], $email['variables']['people'], $email['recipient']['email']]);

        // An admin cancelling isn't "as you asked".
        Notifications::$sent = [];
        $this->register($this->makeUser(), $event);
        $registration = EventRegistration::query()->where('status', EventRegistration::STATUS_AWAITING_PAYMENT)->sole();
        $this->actingAs($this->admin)->postJson('/events/manage/registrations/'.$registration->uid.'/cancel', ['reason' => 'Duplicate'])->assertOk();
        $this->assertNotContains('event.registration.cancelled', $this->sent());
    }
}
