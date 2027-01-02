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
 * starting soon tells everyone registered, and an organiser can write to them.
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

    /** Presses "Send" in the window "Send message": by email to everyone, unless $with says otherwise. */
    private function write(Event $event, array $with = [], $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->admin)->postJson('/events/manage/'.$event->uid.'/message', $with + [
            'by' => ['email'], 'to' => 'everyone', 'subject' => 'See you tomorrow', 'message' => 'Be ready for tomorrow!', 'last' => null,
        ]);
    }

    /** No message of an organiser went, and none is noted. */
    private function assertNothingWritten(): void
    {
        $this->assertSame([], $this->hooks('event.message'));
        $this->assertSame(0, EventMeta::query()->where('meta_key', Event::META_MESSAGED_AT)->count());
        $this->assertSame(0, Activity::query()->where('action', 'event.message_sent')->count());
    }

    public function test_an_organiser_writes_to_everyone_registered(): void
    {
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);
        $event = $this->paidEvent(['title' => 'Walk']);
        $asha = $this->registered($event, ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'phone' => '9800000002']);
        $this->cancelAsPerson($this->registered($event, ['email' => 'gone@example.test', 'phone' => '9800000003']));
        $this->registered($event);

        $this->write($event, ['by' => ['email', 'whatsapp'], 'subject' => "See you\n tomorrow", 'message' => "Be ready!\r\nBring your pass."])->assertOk()
            ->assertJsonPath('message', 'Your message is on its way to 2 people.')
            ->assertJsonPath('redirect_url', route('events.manage.attendees', $event->uid));
        $this->assertSame(['event.message', 'event.message'], $this->sent());
        ['organisation' => $organisation, 'recipient' => $to, 'variables' => $values] = FakeNotifications::$sent[0];
        $this->assertSame([$this->club->id, 'asha@example.test', $asha->phone, ['email', 'whatsapp']], [$organisation, $to['email'], $to['phone'], $to['channels']]);
        $this->assertSame(['Asha Roy', 'Alpha Club', 'Walk', 'Library', 'See you tomorrow', "Be ready!\nBring your pass."],
            [$values['name'], $values['organisation'], $values['event'], $values['place'], $values['subject'], $values['message']]);
        $this->assertSame($event->starts_at->format('j M'), $this->dayIn($values['date']));
        $this->assertStringContainsString($event->uid, $values['event_url']);
        $this->assertSame(['rahul@example.test', 'Rahul Sen'], [FakeNotifications::$sent[1]['recipient']['email'], FakeNotifications::$sent[1]['variables']['name']]);

        // Noted, by the organiser: how many and how, never what they wrote.
        $meta = EventMeta::query()->where('meta_key', Event::META_MESSAGED_AT)->sole();
        $this->assertSame([$event->id, $this->admin->id], [(int) $meta->ref_parent, (int) $meta->created_by]);
        $entry = Activity::query()->where('action', 'event.message_sent')->sole();
        $this->assertSame([$this->club->id, $this->admin->id], [(int) $entry->organisation_id, (int) $entry->user_id]);
        $details = $entry->metas()->pluck('meta_value', 'meta_key');
        $this->assertSame(['2', 'email, whatsapp'], [$details['registrations'], $details['channels']]);
        $this->assertStringNotContainsString('ready', $details->implode(' '));
        $this->assertStringNotContainsString('See you', $details->implode(' '));

        // The second click of a double click: the page still shows that none was sent. Later, on purpose, another one.
        $this->write($event)->assertStatus(422);
        $this->assertCount(1, $this->hooks('event.message'));
        $this->write($event, ['last' => $meta->meta_value])->assertOk();
        $this->assertCount(2, $this->hooks('event.message'));
    }

    public function test_only_the_people_chosen_get_it(): void
    {
        $this->channels(['email' => 'Email']);
        $event = $this->event();
        $chosen = $this->registered($event);
        $this->registered($event);
        $cancelled = $this->registered($event);
        $this->cancelAsPerson($cancelled);
        $elsewhere = $this->registered($this->event(['title' => 'Walk']));

        $this->write($event, ['to' => 'chosen', 'people' => [$cancelled->uid, $elsewhere->uid]])->assertStatus(422)->assertJsonValidationErrors('people');
        $this->assertNothingWritten();

        $this->write($event, ['to' => 'chosen', 'people' => [$cancelled->uid, $chosen->uid, $elsewhere->uid]])->assertOk()
            ->assertJsonPath('message', 'Your message is on its way to 1 person. 2 of those chosen cancelled meanwhile.');
        $this->assertSame([$chosen->user_id], array_column(array_column(FakeNotifications::$sent, 'recipient'), 'user_id'));
        $this->assertSame('1', Activity::query()->where('action', 'event.message_sent')->sole()->metas()->where('meta_key', 'registrations')->value('meta_value'));
    }

    public function test_a_message_that_is_not_complete_is_not_sent(): void
    {
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);
        $this->registered($event = $this->paidEvent());
        foreach ([
            ['by', ['by' => []]],
            ['to', ['to' => null]],
            ['people', ['to' => 'chosen', 'people' => []]],
            ['subject', ['subject' => null]],
            ['message', ['message' => " \n "]],
            ['message', ['by' => ['email', 'whatsapp'], 'message' => str_repeat('a', 601)]],
        ] as [$field, $with]) {
            $this->write($event, $with)->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertNothingWritten();

        // WhatsApp alone has no subject; an email can be longer.
        $this->write($event, ['by' => ['whatsapp'], 'subject' => null, 'message' => str_repeat('a', 600)])->assertOk();
        $this->assertSame([['whatsapp'], ''], [FakeNotifications::$sent[0]['recipient']['channels'], FakeNotifications::$sent[0]['variables']['subject']]);
        $this->write($event, ['message' => str_repeat('a', 601), 'last' => $event->getMeta(Event::META_MESSAGED_AT)])->assertOk();
        $this->assertCount(2, FakeNotifications::$sent);
    }

    public function test_an_organiser_sends_it_to_themselves_first_as_a_test(): void
    {
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);
        $event = $this->event(['title' => 'Walk']);
        $this->registered($event);
        $this->registered($event);

        // Without a mobile on their account: not by WhatsApp alone; with both, only the email goes.
        $this->write($event, ['to' => 'me', 'by' => ['whatsapp']])->assertStatus(422)->assertJsonPath('success', false);
        $this->assertNothingWritten();
        $this->write($event, ['to' => 'me', 'by' => ['email', 'whatsapp']])->assertOk()->assertJsonPath('message', 'The test is on its way to '.$this->admin->email.'.');
        $this->assertSame([['email']], array_column(array_column(FakeNotifications::$sent, 'recipient'), 'channels'));

        FakeNotifications::$sent = FakeNotifications::$hooks = [];
        $this->admin->update(['phone' => '+91 9800000099']);
        $this->write($event, ['to' => 'me', 'by' => ['email', 'whatsapp']])->assertOk()->assertJsonMissingPath('redirect_url')
            ->assertJsonPath('message', 'The test is on its way to '.$this->admin->email.' and +91 9800000099.');
        // To nobody else, in their own name, with what it says about the event.
        $this->assertCount(1, FakeNotifications::$sent);
        ['recipient' => $to, 'variables' => $values] = FakeNotifications::$sent[0];
        $this->assertSame([$this->admin->id, $this->admin->email, '+91 9800000099', ['email', 'whatsapp']], [$to['user_id'], $to['email'], $to['phone'], $to['channels']]);
        $this->assertSame([$this->admin->name, '[Test] See you tomorrow', 'Be ready for tomorrow!', 'Walk'], [$values['name'], $values['subject'], $values['message'], $values['event']]);

        // Not noted as a message sent, so the real one goes right after it, as the page is.
        FakeNotifications::$hooks = [];
        $this->assertNothingWritten();
        $this->write($event)->assertOk();
        $this->assertCount(3, FakeNotifications::$sent);
        $this->assertSame('See you tomorrow', FakeNotifications::$sent[1]['variables']['subject']);
        $this->assertNotNull($event->getMeta(Event::META_MESSAGED_AT));
    }

    public function test_the_preview_shows_the_message_as_people_get_it_and_sends_nothing(): void
    {
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);
        $event = $this->paidEvent(['title' => 'Walk']);
        $asha = $this->registered($event, ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'phone' => '9800000002']);
        // Only the account's email, and no mobile.
        $this->registered($event)->update(['email' => null, 'phone' => null]);
        $preview = fn (array $with = []) => $this->actingAs($this->admin)->postJson('/events/manage/'.$event->uid.'/message/preview', $with + [
            'by' => ['email', 'whatsapp'], 'to' => 'everyone', 'subject' => 'See you', 'message' => 'Be <b>ready</b>!',
        ])->assertOk()->json('data.html');

        $html = $preview();
        foreach (['2 people', '2 with an email', '1 with a mobile', 'As Asha Roy gets it', 'See you', 'Dear Asha Roy', '**Walk**', 'Walk (', 'Be &lt;b&gt;ready&lt;/b&gt;!'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('<b>', $html);

        $one = $preview(['to' => 'chosen', 'people' => [$asha->uid], 'by' => ['whatsapp']]);
        $this->assertStringContainsString('1 person', $one);
        $this->assertStringNotContainsString('Email preview', $one);
        $me = $preview(['to' => 'me']);
        $this->assertStringContainsString('Only you, as a test', $me);
        $this->assertStringContainsString('As '.$this->admin->name.' gets it', $me);
        $this->assertStringContainsString('Write your message', $preview(['message' => '']));
        $this->assertNothingWritten();
    }

    public function test_the_ways_it_can_go_by_and_the_people_to_choose_from(): void
    {
        $event = $this->paidEvent();
        $window = '/events/manage/'.$event->uid.'/message';
        $page = '/events/manage/'.$event->uid.'/attendees';
        $this->channels(['email' => 'Email']);

        // Nobody registered yet: no button, and nothing is sent.
        $this->actingAs($this->admin)->get($page)->assertOk()->assertDontSee('send-message', false);
        $this->write($event)->assertStatus(422);

        $rahul = $this->registered($event);
        $asha = $this->registered($event, ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'phone' => '9800000002']);
        $this->cancelAsPerson($this->registered($event, ['email' => 'gone@example.test', 'phone' => '9800000003']));
        $this->registered($this->event(['title' => 'Walk']));
        $this->actingAs($this->admin)->get($page)->assertOk()->assertSee('data-bs-target="#send-message"', false);
        $this->getJson($window.'/people')->assertOk()->assertJsonPath('data', [
            ['value' => $asha->uid, 'label' => 'Asha Roy', 'hint' => 'asha@example.test · '.$asha->phone],
            ['value' => $rahul->uid, 'label' => 'Rahul Sen', 'hint' => 'rahul@example.test · '.$rahul->phone],
        ]);

        // One that is off says why, and can't be used.
        $this->getJson($window.'/channels')->assertOk()->assertJsonPath('data', [
            ['value' => 'email', 'label' => 'Email'],
            ['value' => 'whatsapp', 'label' => 'WhatsApp', 'disabled' => true, 'hint' => 'Switched off.'],
        ]);
        $this->write($event, ['by' => ['email', 'whatsapp']])->assertStatus(422)->assertJsonValidationErrors('by.1');

        // All off; or no queue on the platform.
        foreach ([[[], false, 'Messages are switched off.'], [['email' => 'Email'], true, "Messages to everyone can't be sent yet"]] as [$on, $waits, $says]) {
            $this->channels($on, $waits);
            $this->actingAs($this->admin)->get($page)->assertOk()->assertSee($says, false);
            $this->write($event)->assertStatus(422);
        }
        $this->assertNothingWritten();
    }

    /** A free event asks for no mobile. */
    public function test_only_those_who_can_be_reached_are_counted_and_with_nobody_nothing_is_sent(): void
    {
        $this->channels(['email' => 'Email', 'whatsapp' => 'WhatsApp']);
        $rahul = $this->registered($event = $this->event());
        $mira = $this->registered($event);
        $mira->forceFill(['phone' => '+91 9800000004'])->save();

        $this->write($event, ['by' => ['whatsapp'], 'subject' => null, 'to' => 'chosen', 'people' => [$rahul->uid]])->assertStatus(422)
            ->assertJsonPath('message', 'Nothing was sent: none of them has a mobile number to send it to.');
        $this->assertNothingWritten();
        $this->write($event, ['by' => ['whatsapp'], 'subject' => null])->assertOk()
            ->assertJsonPath('message', "Your message is on its way to 1 person. 1 can't be reached this way.");
    }

    public function test_the_window_starts_with_the_first_way_that_is_on(): void
    {
        $this->registered($event = $this->paidEvent());
        foreach ([['email' => 'Email', 'whatsapp' => 'WhatsApp'], ['whatsapp' => 'WhatsApp']] as $on) {
            $this->channels($on);
            $this->actingAs($this->admin)->get('/events/manage/'.$event->uid.'/attendees')->assertOk()->assertSee('"by":["'.array_key_first($on).'"]');
        }

        // Email is off for the organisation: by WhatsApp alone.
        $this->write($event, ['by' => ['whatsapp'], 'subject' => null])->assertOk();
        $this->assertSame([['whatsapp']], array_column(array_column(FakeNotifications::$sent, 'recipient'), 'channels'));
    }

    public function test_it_can_go_after_the_start_too_and_the_reminder_still_goes_by_itself(): void
    {
        $this->channels(['email' => 'Email']);
        $event = $this->event(['starts_at' => now()->addHours(20)]);
        $this->registered($event);
        $this->write($event)->assertOk();
        $this->assertNull($event->getMeta(Event::META_REMINDED_AT));
        $this->artisan('event:send-reminders')->assertSuccessful();
        $this->assertCount(1, $this->hooks('event.reminder'));

        $this->travel(2)->days();
        $this->actingAs($this->admin)->get('/events/manage/'.$event->uid.'/attendees')->assertOk()->assertSee('data-bs-target="#send-message"', false)->assertSee('Last sent');
        $this->write($event, ['last' => $event->getMeta(Event::META_MESSAGED_AT)])->assertOk();
        $this->assertCount(2, $this->hooks('event.message'));
    }

    public function test_nobody_else_can_write_to_the_people_or_see_who_they_are(): void
    {
        $this->channels(['email' => 'Email']);
        $this->registered($event = $this->event());
        foreach ([$this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Beta Club'), 'admin')] as $user) {
            foreach ([['GET', '/channels'], ['GET', '/people'], ['POST', '/preview'], ['POST', '']] as [$how, $at]) {
                $answer = $this->actingAs($user)->json($how, '/events/manage/'.$event->uid.'/message'.$at, ['by' => ['email'], 'to' => 'everyone', 'subject' => 'Hello', 'message' => 'Hello']);
                $this->assertContains($answer->getStatusCode(), [403, 404], $how.$at);
            }
        }
        $this->assertNothingWritten();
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
            'event.message' => [['email', 'whatsapp'], [], true],
            'event.agenda_session.cancelled' => [[], [], true],
            'event.crew.added' => [['email'], ['email'], false],
        ], array_map(fn (array $message) => [$message['default'], $message['recommended'], $message['everyone']], $messages));

        // What an organiser writes starts on a line of its own on WhatsApp, after the event in the first line.
        $this->assertSame(['{{organisation}} about {{event}} ({{date}})', '{{message}}'], [$messages['event.message']['short']['from'], $messages['event.message']['short']['text']]);
        // An organisation can't change the wording around what its organisers write.
        $this->assertSame(['event.message'], array_keys(array_filter($messages, fn (array $message) => $message['platform'])));

        // Each wording uses only what it is given, and each email greets the person and is signed by the organisation.
        foreach ($messages as $key => $message) {
            $this->assertStringStartsWith("Dear {{name}},\n\n", $message['email']['body'], $key);
            $this->assertStringEndsWith("\n\n{{organisation}}", $message['email']['body'], $key);
            preg_match_all('/{{(\w+)(?:\|formatted)?}}/', implode(' ', [...$message['email'], ...$message['short']]), $used);
            $this->assertSame([], array_diff($used[1], array_keys($message['variables'])), $key);
            $this->assertSame([], array_diff(array_keys($message['variables']), array_keys($message['sample'])), $key);
        }
    }
}
