<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Testing\TestResponse;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventMeta;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\Fakes\FakeNotifications;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\SendingRules;
use Iquesters\Organisation\Models\Organisation;

/**
 * The hooks the event module fires and the messages declared on them: each way a registration is
 * cancelled tells who did it, and the right message goes once; an event cancelled, moved or
 * starting soon tells everyone registered.
 */
class EventMessagesTest extends TestCase
{
    private const CANCELLED = 'event.registration.cancelled';

    private const BY_ORGANISER = 'event.registration.cancelled_by_organiser';

    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        FakeNotifications::listen();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Talk', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Library', 'registration_open' => true,
        ];
    }

    private function event(array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $this->form($extra))->assertCreated();

        return Event::query()->latest('id')->first();
    }

    private function paidEvent(array $extra = []): Event
    {
        return $this->event($extra + ['is_paid' => true, 'tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']]]);
    }

    private function save(Event $event, array $extra = []): void
    {
        FakeNotifications::$sent = FakeNotifications::$hooks = [];
        $this->actingAs($this->admin)->putJson('/events/manage/'.$event->uid, $this->form($extra))->assertOk();
    }

    /** Registers someone new; what that sent is forgotten. */
    private function registered(Event $event, array $extra = []): EventRegistration
    {
        $user = $this->makeUser();
        $this->register($event, $user, $extra);
        FakeNotifications::$sent = FakeNotifications::$hooks = [];

        return EventRegistration::query()->where('event_id', $event->id)->where('user_id', $user->id)->sole();
    }

    private function register(Event $event, $user, array $extra = []): void
    {
        $this->actingAs($user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $extra + [
            'name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true, 'guests' => $event->is_paid ? [] : 0,
        ])->assertOk();
    }

    private function cancelAsPerson(EventRegistration $registration): void
    {
        $this->actingAs($registration->user, 'sanctum')->postJson('/api/event/v1/me/events/'.$registration->event->uid.'/cancel')->assertOk();
    }

    private function cancelAsOrganiser(EventRegistration $registration): void
    {
        $this->actingAs($this->admin)->postJson('/events/manage/registrations/'.$registration->uid.'/cancel')->assertOk();
    }

    /** @return list<string> */
    private function sent(): array
    {
        return array_column(FakeNotifications::$sent, 'type');
    }

    /** @return list<array{hook: string, data: array}> */
    private function hooks(string $hook): array
    {
        return array_values(array_filter(FakeNotifications::$hooks, fn (array $fired) => $fired['hook'] === $hook));
    }

    /** The registration is cancelled: the hook fired once, says who, and these messages went. */
    private function assertCancelled(EventRegistration $registration, string $by, array $messages): void
    {
        $this->assertSame(EventRegistration::STATUS_CANCELLED, $registration->fresh()->status);
        $this->assertSame([['hook' => self::CANCELLED, 'data' => ['by' => $by]]], $this->hooks(self::CANCELLED));
        $this->assertSame($messages, $this->sent());
    }

    public function test_the_person_cancels(): void
    {
        foreach ([$this->paidEvent(), $this->event()] as $event) {
            $registration = $this->registered($event);
            $this->cancelAsPerson($registration);
            $this->assertCancelled($registration, 'person', [self::CANCELLED]);
        }
    }

    public function test_an_organiser_cancels(): void
    {
        foreach ([$this->paidEvent(), $this->event()] as $event) {
            $registration = $this->registered($event);
            $this->cancelAsOrganiser($registration);
            $this->assertCancelled($registration, 'organiser', [self::BY_ORGANISER]);
            $message = FakeNotifications::$sent[0];
            $this->assertSame([$this->club->id, $registration->user_id], [$message['organisation'], $message['recipient']['user_id']]);
            $this->assertSame(['Talk', 'Alpha Club', 'Library', '1 person'],
                [$message['variables']['event'], $message['variables']['organisation'], $message['variables']['place'], $message['variables']['people']]);

            // Cancelled again: nothing happens.
            $this->cancelAsOrganiser($registration);
            $this->assertCancelled($registration, 'organiser', [self::BY_ORGANISER]);
        }
    }

    public function test_an_admin_cancels_its_order(): void
    {
        $registration = $this->registered($this->paidEvent());
        app(OrderService::class)->cancel($registration->order, 'Duplicate', $this->admin->id);
        $this->assertCancelled($registration, 'order', [self::BY_ORGANISER]);
    }

    public function test_the_system_cancels_its_order(): void
    {
        $registration = $this->registered($this->paidEvent());
        app(OrderService::class)->cancel($registration->order, 'The buyer deleted their account.');
        $this->assertCancelled($registration, 'system', []);
    }

    public function test_not_paid_in_time(): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_minutes' => 25]);
        $registration = $this->registered($this->paidEvent(['limit_places' => true, 'capacity' => 5]));
        $this->travel(26)->minutes();
        $this->artisan('event:expire-bookings')->assertSuccessful();
        $this->assertCancelled($registration, 'time', ['event.registration.expired']);
    }

    public function test_their_account_is_deleted(): void
    {
        $registration = $this->registered($this->event());
        AccountLifecycle::erase($registration->user_id);
        $this->assertCancelled($registration, 'deletion', []);
    }

    public function test_an_event_cancelled_or_over_sends_no_message_for_one_registration(): void
    {
        $cancelled = $this->registered($event = $this->event());
        $this->save($event, ['status' => 'cancelled']);
        FakeNotifications::$sent = FakeNotifications::$hooks = [];
        $this->cancelAsOrganiser($cancelled);
        $this->assertCancelled($cancelled, 'organiser', []);

        $over = $this->registered($this->event(['title' => 'Walk']));
        $this->travel(2)->months();
        $this->cancelAsOrganiser($over);
        $this->assertCancelled($over, 'organiser', []);
    }

    public function test_an_event_is_cancelled(): void
    {
        $event = $this->paidEvent();
        $waiting = $this->registered($event);
        $paid = $this->registered($event, ['email' => 'asha@example.test', 'phone' => '9800000002']);
        app(OrderService::class)->markPaid($paid->order, 'Verified', $this->admin->id);
        $gone = $this->registered($event, ['email' => 'bina@example.test', 'phone' => '9800000003']);
        $this->cancelAsPerson($gone);

        $tickets = ['is_paid' => true, 'tickets' => [['product_id' => $event->tickets()->sole()->product_id, 'name' => 'Entry', 'price' => 300, 'for' => 'everyone']]];
        $this->save($event, ['status' => 'cancelled'] + $tickets);
        $this->assertSame([['hook' => 'event.cancelled', 'data' => []]], FakeNotifications::$hooks);
        // Everyone with a place, once; their registrations stay as they are.
        $this->assertSame(['event.cancelled', 'event.cancelled'], $this->sent());
        $this->assertSame(['rahul@example.test', 'asha@example.test'], array_column(array_column(FakeNotifications::$sent, 'recipient'), 'email'));
        $this->assertSame(['Talk', 'Alpha Club'], [FakeNotifications::$sent[0]['variables']['event'], FakeNotifications::$sent[0]['variables']['organisation']]);
        $this->assertSame([EventRegistration::STATUS_AWAITING_PAYMENT, EventRegistration::STATUS_REGISTERED], [$waiting->fresh()->status, $paid->fresh()->status]);

        // Saved again, still cancelled.
        $this->save($event, ['status' => 'cancelled', 'title' => 'The talk'] + $tickets);
        $this->assertSame([], FakeNotifications::$hooks);
    }

    public function test_an_event_is_moved(): void
    {
        $event = $this->event(['address' => '5 Park Road']);
        $this->registered($event);
        $was = $event->starts_at->copy();
        $later = ['starts_at' => $was->copy()->addDay()->format('Y-m-d\TH:i')];

        // Another date.
        $this->save($event, $later + ['address' => '5 Park Road']);
        $this->assertSame(['event.moved'], $this->sent());
        $values = FakeNotifications::$sent[0]['variables'];
        $this->assertSame([$was->copy()->addDay()->format('j M'), $was->format('j M')],
            [$this->dayIn($values['date']), $this->dayIn($values['old_date'])]);
        $this->assertSame(['Library, 5 Park Road', 'Library, 5 Park Road'], [$values['place'], $values['old_place']]);

        // Another place.
        $this->save($event, $later + ['venue' => 'Town Hall', 'address' => '1 Lake Road']);
        $values = FakeNotifications::$sent[0]['variables'];
        $this->assertSame(['Town Hall, 1 Lake Road', 'Library, 5 Park Road'], [$values['place'], $values['old_place']]);
        $this->assertSame($values['date'], $values['old_date']);

        // Neither: another title, end or way of writing the address.
        $this->save($event, $later + ['title' => 'The talk', 'venue' => 'Town hall', 'address' => '1  Lake Road ', 'ends_at' => $was->copy()->addDay()->addHours(3)->format('Y-m-d\TH:i')]);
        $this->assertSame([], FakeNotifications::$hooks);
    }

    /** "3 Jan" of "Sun, 3 Jan 2027 · 6:00 PM UTC". */
    private function dayIn(string $date): ?string
    {
        return preg_match('/\d{1,2} [A-Z][a-z]{2}/', $date, $m) ? $m[0] : null;
    }

    public function test_who_joins_online_is_not_told_of_another_venue(): void
    {
        $hybrid = ['location_type' => 'hybrid', 'online_url' => 'https://meet.example.test/talk'];
        $event = $this->paidEvent($hybrid);
        $this->registered($event, ['attend_mode' => 'online', 'email' => 'online@example.test']);
        $this->registered($event, ['attend_mode' => 'in_person', 'email' => 'there@example.test']);
        $tickets = $hybrid + ['is_paid' => true, 'tickets' => [['product_id' => $event->tickets()->sole()->product_id, 'name' => 'Entry', 'price' => 300, 'for' => 'everyone']]];

        $this->save($event, ['venue' => 'Town Hall'] + $tickets);
        $this->assertSame(['there@example.test'], array_column(array_column(FakeNotifications::$sent, 'recipient'), 'email'));

        // Another date concerns both.
        $this->save($event, ['venue' => 'Town Hall', 'starts_at' => now()->addMonths(2)->setTime(18, 0)->format('Y-m-d\TH:i')] + $tickets);
        $this->assertSame(['Online', 'Town Hall'], array_column(array_column(FakeNotifications::$sent, 'variables'), 'place'));
    }

    public function test_a_draft_or_an_event_that_is_over_fires_nothing(): void
    {
        $moved = ['venue' => 'Town Hall', 'starts_at' => now()->addMonths(2)->setTime(18, 0)->format('Y-m-d\TH:i')];
        $draft = $this->event(['status' => 'draft']);
        $this->save($draft, ['status' => 'draft'] + $moved);
        $this->assertSame([], FakeNotifications::$hooks);
        // Published with another date, cancelled while a draft.
        $this->save($draft, $moved);
        $this->save($draft, ['status' => 'draft']);
        $this->save($draft, ['status' => 'cancelled']);
        $this->assertSame([], FakeNotifications::$hooks);

        foreach (['published', 'cancelled'] as $status) {
            $over = $this->makeEvent($this->club, ['starts_at' => now()->subWeek(), 'venue' => 'Library']);
            $this->save($over, ['status' => $status] + $moved);
            $this->assertSame([], FakeNotifications::$hooks);
        }
    }

    public function test_the_reminder_goes_once_before_the_event(): void
    {
        $event = $this->makeEvent($this->club, ['title' => 'Walk', 'venue' => 'Library', 'visibility' => 'public', 'starts_at' => now()->addHours(30)]);
        $this->makeEvent($this->club, ['title' => 'Draft', 'status' => 'draft', 'starts_at' => now()->addHours(2)]);
        $this->makeEvent($this->club, ['title' => 'Cancelled', 'status' => 'cancelled', 'starts_at' => now()->addHours(2)]);
        $this->makeEvent($this->club, ['title' => 'Started', 'starts_at' => now()->subHour()]);
        $this->registered($event);

        // Not yet: 24 hours before is the default.
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertSame([], FakeNotifications::$hooks);

        $this->travel(7)->hours();
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertSame([['hook' => 'event.reminder', 'data' => []]], FakeNotifications::$hooks);
        $this->assertSame([['event.reminder', 'Walk', 'Library']],
            array_map(fn (array $m) => [$m['type'], $m['variables']['event'], $m['variables']['place']], FakeNotifications::$sent));
        // Noted by the system, with the status from master data.
        $meta = EventMeta::query()->sole();
        $this->assertSame([$event->id, Event::META_REMINDED_AT, 'active', 0], [(int) $meta->ref_parent, $meta->meta_key, $meta->status, (int) $meta->created_by]);
        $this->assertSame(MasterList::id('entity_status', 'active'), (int) $meta->getRawOriginal('status'));

        // The setting.
        $this->makeEvent($this->club, ['title' => 'Run', 'starts_at' => now()->addHours(40)]);
        ConfProvider::from(Module::EVENT)->update(['reminder_hours' => 48]);
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertCount(2, $this->hooks('event.reminder'));
    }

    /** Presses "Send reminder"; $last: when the last one went, as the page showed it. */
    private function sendReminder(Event $event, ?string $last = null, $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->postJson('/events/manage/'.$event->uid.'/reminder', ['last' => $last]);
    }

    /** The channels that are switched on, e.g. ['email' => 'Email']. */
    private function channels(array $on, bool $waits = false): void
    {
        require_once __DIR__.'/../Fixtures/NotificationChannels.php';
        Channels::$on = $on;
        SendingRules::$waits = $waits;
    }

    public function test_an_organiser_sends_the_reminder_with_a_button(): void
    {
        $event = $this->event(['title' => 'Walk', 'starts_at' => now()->addDays(3)->format('Y-m-d\TH:i')]);
        $page = '/events/manage/'.$event->uid.'/attendees';
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);

        // Nobody registered yet: no button, and nothing is sent.
        $this->actingAs($this->admin)->get($page)->assertOk()->assertDontSee('Send reminder');
        $this->sendReminder($event)->assertStatus(422);

        $this->registered($event);
        $this->registered($event);
        $this->cancelAsPerson($this->registered($event));
        FakeNotifications::$sent = FakeNotifications::$hooks = [];
        $this->actingAs($this->admin)->get($page)->assertOk()->assertSee('2 registrations will get the reminder by Email and WhatsApp.')->assertDontSee('Last sent');

        $this->sendReminder($event)->assertOk()->assertJsonPath('message', 'The reminder is on its way to 2 registrations.');
        $this->assertSame(['event.reminder', 'event.reminder'], $this->sent());
        // The second click of a double click: the page still shows that none was sent.
        $this->sendReminder($event)->assertStatus(422);
        $this->assertCount(1, $this->hooks('event.reminder'));

        // Noted, by the organiser; the automatic one doesn't follow.
        $meta = EventMeta::query()->where('meta_key', Event::META_REMINDED_AT)->sole();
        $this->assertSame([$event->id, $this->admin->id], [(int) $meta->ref_parent, (int) $meta->created_by]);
        $entry = Activity::query()->where('action', 'event.reminder_sent')->sole();
        $this->assertSame($this->club->id, (int) $entry->organisation_id);
        $this->travel(60)->hours();
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->hooks('event.reminder'));

        // Pressed again later, on purpose.
        $this->actingAs($this->admin)->get($page)->assertOk()->assertSee('Last sent');
        $this->sendReminder($event, $meta->meta_value)->assertOk();
        $this->assertCount(2, $this->hooks('event.reminder'));

        // Once it has started there is nothing to remind of.
        $this->travel(13)->hours();
        $this->actingAs($this->admin)->get($page)->assertOk()->assertDontSee('Send reminder');
        $this->sendReminder($event, $event->getMeta(Event::META_REMINDED_AT))->assertStatus(422);
        $this->assertCount(2, $this->hooks('event.reminder'));
    }

    public function test_the_reminder_button_sends_nothing_while_it_is_switched_off_or_for_others(): void
    {
        $event = $this->event();
        $this->registered($event);
        // Switched off by the organisation; or no queue on the platform, which its settings can't change.
        foreach ([[[], false, 'is switched off'], [['email' => 'Email'], true, 'message queue is off']] as [$on, $waits, $says]) {
            $this->channels($on, $waits);
            $this->actingAs($this->admin)->get('/events/manage/'.$event->uid.'/attendees')->assertOk()->assertSee($says);
            $this->sendReminder($event)->assertStatus(422);
        }

        // Not by a member, nor by the admin of another organisation.
        $this->channels(['email' => 'Email']);
        $this->assertContains($this->sendReminder($event, null, $this->memberOf($this->club))->getStatusCode(), [403, 404]);
        $this->assertContains($this->sendReminder($event, null, $this->memberOf($this->makeOrganisation('Beta Club'), 'admin'))->getStatusCode(), [403, 404]);
        $this->assertSame([], $this->hooks('event.reminder'));
        $this->assertSame(0, EventMeta::query()->where('meta_key', Event::META_REMINDED_AT)->count());
    }

    public function test_no_reminder_goes_by_itself_when_the_setting_is_0(): void
    {
        ConfProvider::from(Module::EVENT)->update(['reminder_hours' => 0]);
        $event = $this->event(['starts_at' => now()->addHours(2)->format('Y-m-d\TH:i')]);
        $this->registered($event);
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertSame([], $this->hooks('event.reminder'));
        $this->assertNull($event->getMeta(Event::META_REMINDED_AT));
    }

    public function test_an_event_moved_after_its_reminder_gets_another_one(): void
    {
        $event = $this->event(['starts_at' => now()->addHours(20)]);
        $this->registered($event);
        $this->artisan('event:send-reminders')->assertSuccessful();

        // A little later the same day: people had their reminder.
        $this->save($event, ['starts_at' => now()->addHours(22)->format('Y-m-d\TH:i')]);
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertSame([], $this->hooks('event.reminder'));

        // Another day: again, before the new date.
        $this->save($event, ['starts_at' => now()->addDays(8)->format('Y-m-d\TH:i')]);
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertSame([], $this->hooks('event.reminder'));
        $this->travel(7 * 24 + 4)->hours();
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->hooks('event.reminder'));
    }

    public function test_joining_online_the_link_goes_first_and_alone_when_nobody_comes_in_person(): void
    {
        $free = ['location_type' => 'hybrid', 'online_url' => 'https://meet.example.test/talk', 'is_paid' => true, 'tickets' => [['name' => 'Entry', 'price' => 0, 'for' => 'everyone']]];
        $guest = ['name' => 'Amit', 'relation' => 'sibling', 'gender' => 'male', 'age_group' => 'adult', 'attend_mode' => 'in_person', 'meal' => 'veg'];

        // With nothing to pay the link goes twice, as before: when its order is paid, and when they have registered.
        $kinds = fn () => array_values(array_unique($this->sent()));
        $this->register($this->event($free), $this->makeUser(), ['attend_mode' => 'online']);
        $this->assertSame(['event.online.join'], $kinds());
        $this->assertSame(['1 person', 'https://meet.example.test/talk'], [FakeNotifications::$sent[0]['variables']['people'], FakeNotifications::$sent[0]['variables']['online_url']]);

        FakeNotifications::$sent = [];
        $this->register($this->event($free), $this->makeUser(), ['attend_mode' => 'online', 'guests' => [$guest]]);
        $this->assertSame(['event.online.join', 'event.registration.confirmed'], $kinds());

        FakeNotifications::$sent = [];
        $this->register($this->event($free), $this->makeUser(), ['attend_mode' => 'in_person']);
        $this->assertSame(['event.registration.confirmed'], $this->sent());

        // To pay: the link once it is paid (payment tells them it is confirmed).
        FakeNotifications::$sent = [];
        $user = $this->makeUser();
        $this->register($this->event(['tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']]] + $free), $user, ['attend_mode' => 'online']);
        $this->assertSame(['event.registration.received'], $this->sent());
        app(OrderService::class)->markPaid(EventRegistration::query()->where('user_id', $user->id)->sole()->order, 'Verified', $this->admin->id);
        $this->assertSame(['event.registration.received', 'event.online.join'], $this->sent());
    }

    public function test_changing_a_registration_before_paying(): void
    {
        $registration = $this->registered($event = $this->paidEvent());
        $this->actingAs($registration->user, 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/change', [
            'name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg',
            'guests' => [['name' => 'Bina', 'relation' => 'sibling', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg']],
        ])->assertOk();
        $this->assertSame(['event.registration.updated'], $this->sent());
        $values = FakeNotifications::$sent[0]['variables'];
        $this->assertSame(['Added Bina', '₹300.00', '₹600.00', '2 people'], [$values['changes'], $values['previous_amount'], $values['amount'], $values['people']]);
    }

    public function test_which_messages_there_are_and_how_they_start(): void
    {
        $messages = array_filter(Messages::all(), fn (array $message) => $message['module'] === 'event');
        // On at first, recommended, to everyone.
        $this->assertSame([
            'event.registration.received' => [['email'], ['email'], false],
            'event.registration.confirmed' => [['email'], ['email', 'whatsapp'], false],
            'event.registration.updated' => [['email'], ['email'], false],
            'event.registration.expired' => [['email'], ['email', 'whatsapp'], false],
            'event.registration.cancelled' => [[], [], false],
            'event.registration.cancelled_by_organiser' => [['email'], ['email'], false],
            'event.online.join' => [['email'], ['email'], false],
            'event.cancelled' => [['email'], ['email'], true],
            'event.moved' => [['email'], ['email'], true],
            'event.reminder' => [[], [], true],
            'event.agenda_session.cancelled' => [[], [], true],
            'event.crew.added' => [['email'], ['email'], false],
        ], array_map(fn (array $message) => [$message['default'], $message['recommended'], $message['everyone']], $messages));

        // Each wording uses only what it is given, and each email greets the person and is signed by the organisation.
        foreach ($messages as $key => $message) {
            $this->assertStringStartsWith("Dear {{name}},\n\n", $message['email']['body'], $key);
            $this->assertStringEndsWith("\n\n{{organisation}}", $message['email']['body'], $key);
            preg_match_all('/{{(\w+)}}/', implode(' ', [...$message['email'], ...$message['short']]), $used);
            $this->assertSame([], array_diff($used[1], array_keys($message['variables'])), $key);
            $this->assertSame([], array_diff(array_keys($message['variables']), array_keys($message['sample'])), $key);
        }
    }
}
