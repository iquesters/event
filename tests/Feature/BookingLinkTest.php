<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\BookingVisits;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\Support\OrganisationProfile;
use PHPUnit\Framework\Attributes\DataProvider;

/** An event people book on the organiser's own website (Support\BookingLink, Services\BookingVisits). */
class BookingLinkTest extends TestCase
{
    private const LINK = 'https://www.tickets.example.com/final-showdown?utm=shoz';

    private const PHONE = 'Mozilla/5.0 (Linux; Android 15; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Mobile Safari/537.36';

    private const COMPUTER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36';

    private Organisation $club;

    private $superAdmin;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('The Stadium');
        $this->superAdmin = $this->makeUser('super-admin');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Final Showdown', 'description' => 'New Year’s Eve.', 'venue' => 'Town Hall', 'city' => 'Kolkata',
            'starts_at' => now()->addDays(4)->format('Y-m-d\TH:i'), 'visibility' => 'public', 'status' => 'published', 'registration_open' => true,
        ];
    }

    private function elsewhere(array $extra = []): array
    {
        return $extra + ['booking_mode' => 'external', 'booking_url' => self::LINK, 'booking_label' => 'Book a table', 'booking_price_text' => 'From ₹2,000'];
    }

    private function save($user, array $form, ?Event $event = null): TestResponse
    {
        $answer = $this->actingAs($user)->json($event ? 'PUT' : 'POST', '/events/manage'.($event ? '/'.$event->uid : ''), $form);
        auth()->forgetGuards();

        return $answer;
    }

    private function event(array $extra = []): Event
    {
        $this->save($this->superAdmin, $this->form($this->elsewhere($extra)))->assertCreated();

        return Event::query()->latest('id')->firstOrFail();
    }

    private function details(Event $event, $user = null): array
    {
        $answer = $user ? $this->actingAs($user)->getJson('/api/event/v1/public/events/'.$event->uid) : $this->getJson('/api/event/v1/public/events/'.$event->uid);
        auth()->forgetGuards();

        return $answer->assertOk()->json('response_schema.data');
    }

    /** With the uid every real account has. */
    private function known($user)
    {
        $user->forceFill(['uid' => Uid::make()])->save();

        return $user;
    }

    private function click(Event $event, array $headers = [], string $from = 'page', string $ip = '203.0.113.5'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->get("/e/{$event->uid}/book?from={$from}", $headers + ['User-Agent' => self::PHONE]);
    }

    public function test_the_organisation_makes_the_event_and_a_super_admin_moves_its_booking(): void
    {
        // The organisation's admin: a draft, whatever they send about booking is left out.
        $this->save($this->admin, $this->form($this->elsewhere(['status' => 'draft'])))->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        $this->assertSame(['own', null, null, null], [$event->booking_mode, $event->booking_url, $event->booking_label, $event->booking_price_text]);

        // They get no choice in the form; a super admin gets both.
        $this->actingAs($this->admin)->getJson('/events/manage/options/booking')->assertOk()->assertExactJson(['success' => true, 'data' => []]);
        $this->actingAs($this->superAdmin)->getJson('/events/manage/options/booking')->assertJsonPath('data.0.value', 'own')->assertJsonPath('data.1.value', 'external');
        auth()->forgetGuards();

        // A super admin sets the link and publishes; what the hidden fields still hold isn't kept.
        $this->save($this->superAdmin, $this->form($this->elsewhere([
            'limit_places' => true, 'capacity' => 50, 'is_paid' => true, 'tickets' => [['name' => '', 'price' => '']], 'meal_mode' => 'paid', 'meal_price' => '',
        ])), $event)->assertOk();
        $event->refresh();
        $this->assertSame(['external', self::LINK, 'Book a table', 'From ₹2,000'], [$event->booking_mode, $event->booking_url, $event->booking_label, $event->booking_price_text]);
        $this->assertSame([null, false, 'off'], [$event->capacity, $event->is_paid, $event->meal_mode]);

        // The organisation's admin still edits the rest, sees the link and can't change it.
        $this->save($this->admin, $this->form(['description' => 'Doors at eight.', 'booking_mode' => 'own', 'booking_url' => 'https://other.example.org']), $event)->assertOk()
            ->assertJsonPath('data.booking_url', self::LINK)->assertJsonPath('data.may_change_booking', false);
        $this->assertSame(['Doors at eight.', 'external', self::LINK], [$event->refresh()->description, $event->booking_mode, $event->booking_url]);
        $this->actingAs($this->admin)->postJson('/events/manage/booking/preview?event='.$event->uid, ['booking_url' => 'https://other.example.org'])
            ->assertOk()->assertSee('tickets.example.com')->assertDontSee('other.example.org');

        // The change is in the activity log: the website, never the link itself (it may hold a mobile).
        $log = DB::table('activities')->where('record_uid', $event->uid)->pluck('id');
        $details = DB::table('activity_metas')->whereIn('ref_parent', $log)->pluck('meta_value')->implode(' ');
        $this->assertStringContainsString('tickets.example.com', $details);
        $this->assertStringNotContainsString('final-showdown', $details);

        // Back here: the link goes.
        $this->save($this->superAdmin, $this->form(['booking_mode' => 'own', 'booking_url' => self::LINK]), $event)->assertOk();
        $this->assertSame(['own', null], [$event->refresh()->booking_mode, $event->booking_url]);
        $this->assertSame('Free', $this->details($event)['price_label']);
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function badLinks(): array
    {
        return [
            'none' => ['', 'Enter the link people book on.'],
            'http' => ['http://tickets.example.com', 'Enter the full link, starting with https://.'],
            'a script' => ['javascript:alert(1)', 'Enter the full link, starting with https://.'],
            'data' => ['data:text/html,hello', 'Enter the full link, starting with https://.'],
            'no https' => ['tickets.example.com', 'Enter the full link, starting with https://.'],
            'too long' => ['https://tickets.example.com/'.str_repeat('a', 500), 'The link is too long: at most 500 characters.'],
        ];
    }

    #[DataProvider('badLinks')]
    public function test_only_a_full_https_link_is_saved(string $link, string $message): void
    {
        $this->save($this->superAdmin, $this->form($this->elsewhere(['booking_url' => $link])))->assertUnprocessable()->assertJsonPath('errors.booking_url.0', $message);
        $this->assertSame(0, Event::query()->count());
    }

    public function test_a_whatsapp_link_works_and_empty_words_have_defaults(): void
    {
        $event = $this->event(['booking_url' => 'https://wa.me/919800000001', 'booking_label' => '', 'booking_price_text' => '']);
        $data = $this->details($event);
        $this->assertSame(['wa.me', 'Get tickets', null, 'See booking site'], [$data['booking']['host'], $data['booking']['label'], $data['booking']['price_text'], $data['price_label']]);
        $this->click($event)->assertRedirect('https://wa.me/919800000001');
    }

    public function test_the_page_and_the_cards_show_the_event_with_its_booking_link_and_never_free(): void
    {
        $event = $this->event();
        $data = $this->details($event);
        // Everything else of the event as always.
        $this->assertSame(['Final Showdown', 'New Year’s Eve.', 'Town Hall', 'Kolkata'], [$data['title'], $data['description'], $data['place'], $data['city']]);
        $this->assertSame(['mode' => 'external', 'open' => true, 'url' => self::LINK, 'label' => 'Book a table', 'price_text' => 'From ₹2,000', 'host' => 'tickets.example.com', 'closed_reason' => null, 'open_url' => url("/e/{$event->uid}/book")], $data['booking']);
        // An app that doesn't know booking links shows this in place of its own button.
        $this->assertSame([false, 'Bookings are taken on tickets.example.com.', 'From ₹2,000', []], [$data['registration_open'], $data['registration_closed_reason'], $data['price_label'], $data['tickets']]);
        $this->assertStringNotContainsString('register', $data['register_url']);

        // Neither Free nor Paid; still found by its name, and among the events one can still book.
        $titles = fn (string $query) => $this->getJson('/api/event/v1/public/events?'.$query)->assertOk()->json('response_schema.data.*.title');
        $this->assertSame([[], [], ['Final Showdown'], ['Final Showdown']], [$titles('price=free'), $titles('price=paid'), $titles('q=showdown'), $titles('available=1')]);

        // This app's own pages: the button in a new tab, the price as typed, no sign-in text.
        $this->get('/e/'.$event->uid)->assertOk()->assertSee('Book a table')->assertSee('From ₹2,000')->assertSee('rel="noopener nofollow"', false)
            ->assertSee('book on tickets.example.com', false)->assertDontSee('Sign in and register')->assertDontSee('Free');
        $this->actingAs($this->memberOf($this->club))->get('/events/'.$event->uid)->assertOk()->assertSee('Book a table')->assertSee("/e/{$event->uid}/book", false);
        auth()->forgetGuards();
        $this->club->setMetaValue(OrganisationProfile::PUBLIC_PAGE, '1');
        $this->get('/o/'.$this->club->uid)->assertOk()->assertSee('Final Showdown')->assertSee('Book a table')->assertDontSee('Register');
    }

    public function test_nobody_registers_here(): void
    {
        $event = $this->event();
        $member = $this->memberOf($this->club);
        $this->actingAs($member);
        $says = 'Bookings are taken on tickets.example.com.';
        $this->getJson("/api/event/v1/me/events/{$event->uid}/registration")->assertOk()->assertJsonPath('response_schema.data.may_register', false)->assertJsonPath('response_schema.data.reason', $says);
        foreach (['register', 'quote', 'seats/hold'] as $call) {
            $this->postJson("/api/event/v1/me/events/{$event->uid}/{$call}", ['seats' => []])->assertUnprocessable()->assertJsonPath('message', $says);
        }
        $this->post("/events/{$event->uid}/register");
        $this->assertSame([0, 0], [EventRegistration::query()->count(), DB::table('orders')->count()]);
    }

    public function test_an_event_booked_elsewhere_uses_none_of_our_features(): void
    {
        $on = ['features' => ['schedule', 'screens'], 'feedback_enabled' => true, 'feedback_anonymous' => true];
        $this->save($this->admin, $this->form($on))->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        $this->assertSame([['schedule', 'screens'], true], [EventFeatures::of($event), $event->feedback_enabled]);

        // Whoever saves it, whatever the form still held.
        foreach ([[$this->superAdmin, $this->elsewhere($on)], [$this->admin, $on]] as [$user, $sent]) {
            $this->save($user, $this->form($sent), $event)->assertOk();
            $event = $event->fresh();
            $this->assertSame(['external', [], false, false], [$event->booking_mode, EventFeatures::of($event), $event->feedback_enabled, $event->feedback_anonymous]);
        }
    }

    public function test_the_link_to_join_online_is_theirs_to_send(): void
    {
        foreach (['online', 'hybrid'] as $where) {
            $event = $this->event(['location_type' => $where, 'online_url' => 'https://meet.example.com/private']);
            $this->assertNull($event->online_url, $where);
            $this->save($this->admin, $this->form(['location_type' => $where]), $event)->assertOk();
            $this->actingAs($this->memberOf($this->club))->get('/events/'.$event->uid)->assertOk()->assertDontSee('meet.example.com')->assertDontSee('the link comes by email');
            auth()->forgetGuards();
        }
        // Booked here it is asked, as before.
        $this->save($this->admin, $this->form(['location_type' => 'online']))->assertUnprocessable()->assertJsonValidationErrors('online_url');
    }

    public function test_its_pages_say_that_it_is_online_and_promise_no_link(): void
    {
        $member = $this->memberOf($this->club);
        foreach (['online' => ['Online', '· Online'], 'hybrid' => ['Or join online', '+ online']] as $where => [$onThePage, $inTheList]) {
            $event = $this->event(['location_type' => $where, 'title' => 'Showdown '.$where]);
            $this->actingAs($member)->get('/events/'.$event->uid)->assertOk()->assertSeeInOrder(['Where', $onThePage]);
            $this->get('/events')->assertOk()->assertSeeInOrder(['Showdown '.$where, $inTheList]);
            auth()->forgetGuards();
            $this->get('/e/'.$event->uid)->assertOk()->assertSee($onThePage)->assertDontSee('link is shared');
        }
        // Booked here: as before.
        $this->save($this->admin, $this->form(['location_type' => 'hybrid', 'online_url' => 'https://meet.example.com/private']))->assertCreated();
        $here = Event::query()->latest('id')->firstOrFail();
        $this->get('/e/'.$here->uid)->assertOk()->assertSee('Or join online: the link is shared with people who register online.');
        $this->actingAs($member)->get('/events/'.$here->uid)->assertOk()->assertSee('the link comes by email')->assertDontSee('Or join online');
    }

    public function test_a_changed_link_is_saved_when_the_choice_itself_did_not_load(): void
    {
        $event = $this->event();
        $sent = ['booking_mode' => null, 'booking_url' => 'https://new.example.com/book', 'booking_label' => 'Reserve', 'booking_price_text' => ''];
        $this->save($this->superAdmin, $this->form($sent), $event)->assertOk();
        $this->assertSame(['external', 'https://new.example.com/book', 'Reserve', null], [$event->refresh()->booking_mode, $event->booking_url, $event->booking_label, $event->booking_price_text]);
        // Still checked; nothing sent at all leaves it as it is.
        $this->save($this->superAdmin, $this->form(['booking_url' => 'http://new.example.com'] + $sent), $event)->assertUnprocessable()->assertJsonValidationErrors('booking_url');
        $this->save($this->superAdmin, $this->form(), $event)->assertOk();
        $this->assertSame('https://new.example.com/book', $event->refresh()->booking_url);
    }

    public function test_booking_stays_here_once_people_have_registered(): void
    {
        $this->save($this->superAdmin, $this->form())->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        $this->actingAs($this->memberOf($this->club))->postJson("/api/event/v1/me/events/{$event->uid}/register")->assertOk();
        auth()->forgetGuards();

        $this->save($this->superAdmin, $this->form($this->elsewhere()), $event)->assertUnprocessable()
            ->assertJsonPath('errors.booking_mode.0', 'People have already registered on '.config('app.name').', so booking can\'t move to another website.');
        $this->assertSame('own', $event->refresh()->booking_mode);

        EventRegistration::query()->update(['status' => EventRegistration::STATUS_CANCELLED]);
        $this->save($this->superAdmin, $this->form($this->elsewhere()), $event)->assertOk();
    }

    public function test_a_booking_whose_time_ran_out_stays_cancelled_when_the_move_is_refused(): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_minutes' => 25]);
        $this->save($this->admin, $this->form(['is_paid' => true, 'limit_places' => true, 'capacity' => 10, 'tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']]]))->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        foreach (['late', 'intime'] as $i => $who) {
            $this->actingAs($this->makeUser(), 'sanctum')->postJson("/api/event/v1/me/events/{$event->uid}/register", ['name' => 'Rahul Sen', 'phone' => '980000000'.$i, 'email' => $who.'@example.test', 'gender' => 'male', 'meal' => 'veg', 'accept_terms' => true, 'guests' => []])->assertOk();
        }
        auth()->forgetGuards();
        [$late, $inTime] = EventRegistration::query()->orderBy('id')->get()->all();
        foreach ([$late, $late->order] as $row) {
            $row->forceFill(['pay_by' => now()->subMinute()])->save();
        }

        $this->save($this->superAdmin, $this->form($this->elsewhere()), $event)->assertUnprocessable()->assertJsonValidationErrors('booking_mode');
        $this->assertSame(['own', EventRegistration::STATUS_CANCELLED, EventRegistration::STATUS_AWAITING_PAYMENT], [$event->refresh()->booking_mode, $late->refresh()->status, $inTime->refresh()->status]);
    }

    public function test_the_button_goes_when_the_event_is_cancelled_over_or_closed(): void
    {
        $event = $this->event();
        foreach ([
            'This event was cancelled.' => ['status' => 'cancelled'],
            'This event is over.' => ['starts_at' => now()->subDays(2), 'ends_at' => now()->subDay()],
            'Registration is closed.' => ['registration_open' => false],
        ] as $reason => $change) {
            $event->forceFill($change)->save();
            $booking = $this->details($event)['booking'];
            $this->assertSame([false, null, null, $reason], [$booking['open'], $booking['url'], $booking['open_url'], $booking['closed_reason']]);
            $this->get('/e/'.$event->uid)->assertOk()->assertSee($reason)->assertDontSee('Book a table');
            // An address kept from before goes to the event, and counts nothing.
            $this->click($event)->assertRedirect(route('events.public', $event->uid));
            $event->forceFill(['status' => 'published', 'registration_open' => true, 'starts_at' => now()->addDays(4), 'ends_at' => null])->save();
        }
        $this->assertSame(0, EventBookingVisit::query()->where('kind', 'forward')->count());
    }

    public function test_every_click_is_counted(): void
    {
        $event = $this->event();
        // Three clicks a minute apart: three forwards, one visitor. A double click counts once.
        foreach (range(1, 3) as $n) {
            $this->click($event)->assertRedirect(self::LINK);
            $this->click($event)->assertRedirect(self::LINK);
            $this->travel(1)->minutes();
        }
        $rows = EventBookingVisit::query()->where('kind', 'forward')->get();
        $this->assertSame([3, 1], [$rows->count(), $rows->unique('visitor')->count()]);
        $this->assertSame([$event->id, (int) $event->organisation_id, 'page', 'phone', 'tickets.example.com'], [$rows[0]->event_id, $rows[0]->organisation_id, $rows[0]->place, $rows[0]->device, $rows[0]->booking_host]);

        // Someone else, on a computer, from the app's button; an unknown place is the page.
        $this->click($event, ['User-Agent' => self::COMPUTER], 'app', '203.0.113.9');
        $this->click($event, ['User-Agent' => self::COMPUTER], 'https://bad.example', '203.0.113.10')->assertRedirect(self::LINK);
        $this->assertSame([['app', 'computer'], ['page', 'computer']], EventBookingVisit::query()->latest('id')->take(2)->get()->reverse()->map(fn ($v) => [$v->place, $v->device])->values()->all());

        // The next day it is another code.
        $this->travel(1)->days();
        $this->click($event);
        $this->assertNotSame($rows[0]->visitor, EventBookingVisit::query()->latest('id')->first()->visitor);
    }

    public function test_a_click_says_who_it_was(): void
    {
        $event = $this->event();
        [$person, $other] = [$this->known($this->makeUser()), $this->known($this->makeUser())];
        $who = fn () => array_values(EventBookingVisit::query()->latest('id')->firstOrFail()->only(['kind', 'user_id', 'ip_address', 'user_agent']));
        $press = fn (string $address, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($address, ['User-Agent' => self::PHONE])->assertRedirect(self::LINK);

        // A guest: the address and the browser.
        $this->click($event);
        $this->assertSame(['forward', null, '203.0.113.5', self::PHONE], $who());
        $this->click($event, ['User-Agent' => self::PHONE.str_repeat('x', 2000)], ip: '203.0.113.6');
        $this->assertSame(1000, strlen($who()[3]));

        // Signed in here: their account only.
        $this->actingAs($person);
        $this->click($event, ip: '203.0.113.7');
        auth()->forgetGuards();
        $this->assertSame(['forward', $person->id, null, null], $who());

        // Signed in on the attendee website or in the app: the button they were given says so.
        $address = $this->details($event, $person)['booking']['open_url'];
        $press($address.'&from=app', '203.0.113.8');
        $this->assertSame(['forward', $person->id, null, null], $who());

        // An address made up or changed names nobody.
        $press("/e/{$event->uid}/book?by={$person->uid}&until=".now()->addHour()->getTimestamp(), '203.0.113.9');
        $this->assertSame(['forward', null, '203.0.113.9', self::PHONE], $who());
        $press(str_replace($person->uid, $other->uid, $address), '203.0.113.10');
        $this->assertSame(['forward', null, '203.0.113.10', self::PHONE], $who());

        // Two hours later the button still works, as a guest's.
        $this->travel(121)->minutes();
        $press($address, '203.0.113.11');
        $this->assertSame(['forward', null, '203.0.113.11', self::PHONE], $who());
        $this->assertSame(7, EventBookingVisit::query()->count());
    }

    public function test_a_page_view_does_not_say_who_it_was(): void
    {
        $event = $this->event();
        $this->actingAs($this->makeUser())->get('/events/'.$event->uid, ['User-Agent' => self::PHONE])->assertOk();
        auth()->forgetGuards();
        $this->postJson("/api/event/v1/public/events/{$event->uid}/booking-views", ['agent' => self::COMPUTER])->assertOk();
        $this->assertSame([['view', null, null, null], ['view', null, null, null]], EventBookingVisit::query()->get()->map(fn ($v) => array_values($v->only(['kind', 'user_id', 'ip_address', 'user_agent'])))->all());
    }

    public function test_organisers_do_not_get_to_see_who_clicked(): void
    {
        $this->click($this->event());
        $this->actingAs($this->admin)->getJson('/api/foundation/v1/entity/list/event_booking_visits')->assertForbidden();
    }

    public function test_bots_admins_and_browsers_looking_ahead_are_not_counted(): void
    {
        $event = $this->event();
        foreach (['Googlebot/2.1 (+http://www.google.com/bot.html)', 'WhatsApp/2.24.1 A', 'facebookexternalhit/1.1', 'TelegramBot (like TwitterBot)', 'curl/8.5.0', ' '] as $agent) {
            $this->click($event, ['User-Agent' => $agent])->assertRedirect(self::LINK);
        }
        $this->click($event, ['Sec-Purpose' => 'prefetch;prerender']);
        foreach ([$this->admin, $this->superAdmin] as $manager) {
            $this->actingAs($manager);
            $this->click($event)->assertRedirect(self::LINK);
            auth()->forgetGuards();
            // Signed in on the attendee website only: their button is the link itself.
            $this->assertSame(self::LINK, $this->details($event, $manager)['booking']['open_url']);
        }
        $this->assertSame(0, EventBookingVisit::query()->count());
        // A phone whose make ends in "bot" is a person.
        $this->click($event, ['User-Agent' => 'Mozilla/5.0 (Linux; Android 13; CUBOT NOTE 21) Chrome/120.0 Mobile']);
        $this->assertSame(1, EventBookingVisit::query()->count());
    }

    public function test_the_click_goes_through_when_counting_fails(): void
    {
        $event = $this->event();
        Cache::shouldReceive('add')->andThrow(new \RuntimeException('no cache'));
        $this->assertFalse(app(BookingVisits::class)->record($event, 'forward', 'page', self::PHONE, '203.0.113.5'));
        $this->assertSame(0, EventBookingVisit::query()->count());
    }

    public function test_the_attendee_website_says_when_the_page_is_opened(): void
    {
        $event = $this->event();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])->postJson("/api/event/v1/public/events/{$event->uid}/booking-views", ['agent' => self::PHONE])->assertOk();
        $this->click($event);
        $rows = EventBookingVisit::query()->orderBy('id')->get();
        // The same person in both, so the report can say how many of those who looked went on.
        $this->assertSame([['view', 'forward'], 1], [$rows->pluck('kind')->all(), $rows->unique('visitor')->count()]);

        $this->save($this->superAdmin, $this->form(['title' => 'Booked here']))->assertCreated();
        $here = Event::query()->latest('id')->firstOrFail();
        $this->postJson("/api/event/v1/public/events/{$here->uid}/booking-views", ['agent' => self::PHONE])->assertOk();
        $this->assertSame(2, EventBookingVisit::query()->count());

        // The app says which phone it is; the code is made from the address it asks from.
        $this->postJson("/api/event/v1/public/events/{$event->uid}/booking-views", ['agent' => 'Shoz app; Android 15; A06', 'place' => 'app'])->assertOk();
        $app = EventBookingVisit::query()->latest('id')->firstOrFail();
        $this->assertSame([3, 'view', 'app', 'phone'], [EventBookingVisit::query()->count(), $app->kind, $app->place, $app->device]);
    }

    public function test_nobody_can_make_up_visitors_or_fill_the_numbers_from_one_address(): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_views_per_hour' => 2]);
        [$event, $other] = [$this->event(), $this->event()];
        $view = fn (Event $event, string $who, string $ip = '203.0.113.5', ?string $uid = null) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/event/v1/public/events/'.($uid ?? $event->uid).'/booking-views', ['agent' => self::PHONE, 'who' => $who]);

        // The visitor's code is made here: a made-up one changes nothing, the same person stays one.
        $view($event, str_repeat('a', 64))->assertOk();
        $this->travel(6)->seconds();
        $view($event, str_repeat('b', 64))->assertOk();
        $this->assertSame([2, 1], [EventBookingVisit::query()->count(), EventBookingVisit::query()->distinct()->count('visitor')]);

        // That was this address's hour for this event, however its uid is written; not for another event, nor for someone else.
        $this->travel(6)->seconds();
        $view($event, '')->assertOk();
        $view($event, '', uid: strtoupper($event->uid))->assertOk();
        $this->assertSame(2, EventBookingVisit::query()->count());
        $view($other, '')->assertOk();
        $view($event, '', '203.0.113.6')->assertOk();
        $this->assertSame(4, EventBookingVisit::query()->count());
        $this->travel(61)->minutes();
        $view($event, '')->assertOk();
        $this->assertSame(5, EventBookingVisit::query()->count());
    }

    public function test_the_hourly_limit_is_one_for_this_apps_pages_and_the_api(): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_views_per_hour' => 2]);
        $event = $this->event();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5']);
        // A new browser each time is a new visitor, but the address stays one. The page always opens.
        foreach ([1, 2, 2, 2] as $i => $counted) {
            $this->get('/e/'.$event->uid, ['User-Agent' => self::PHONE.' '.$i])->assertOk()->assertSee('Book a table');
            $this->assertSame($counted, EventBookingVisit::query()->count());
        }
        $this->postJson("/api/event/v1/public/events/{$event->uid}/booking-views", ['agent' => self::COMPUTER])->assertOk();
        $this->actingAs($this->makeUser())->get('/events/'.$event->uid, ['User-Agent' => self::COMPUTER])->assertOk();
        auth()->forgetGuards();
        $this->assertSame(2, EventBookingVisit::query()->count());
        // Pressing the button is counted as always.
        $this->click($event)->assertRedirect(self::LINK);
        $this->assertSame(1, EventBookingVisit::query()->where('kind', 'forward')->count());
        $this->travel(61)->minutes();
        $this->get('/e/'.$event->uid, ['User-Agent' => self::PHONE])->assertOk();
        $this->assertSame(3, EventBookingVisit::query()->where('kind', 'view')->count());
    }

    public function test_a_members_only_event_keeps_its_link_to_those_who_may_see_it(): void
    {
        $event = $this->event(['visibility' => 'members']);
        $this->click($event)->assertNotFound();
        $address = $this->details($event, $this->known($this->memberOf($this->club)))['booking']['open_url'];
        $this->withHeaders(['User-Agent' => self::PHONE])->get($address.'&from=app')->assertRedirect(self::LINK);
        $this->get(str_replace('signature=', 'signature=0', $address))->assertNotFound();
        $this->assertSame(['app'], EventBookingVisit::query()->pluck('place')->all());
        // It goes on working when it no longer says whose it is.
        $this->travel(3)->hours();
        $this->withHeaders(['User-Agent' => self::PHONE])->get($address)->assertRedirect(self::LINK);
        $this->assertSame([true, false], EventBookingVisit::query()->orderBy('id')->get()->map(fn ($v) => $v->user_id !== null)->all());

        // The event page of who is signed in counts a view, for members only events too; not the organisers' own.
        foreach ([[$this->memberOf($this->club), 1], [$this->admin, 1]] as [$user, $views]) {
            $this->actingAs($user)->get('/events/'.$event->uid, ['User-Agent' => self::PHONE])->assertOk();
            $this->assertSame($views, EventBookingVisit::query()->where(['kind' => 'view', 'place' => 'page'])->count());
        }
        auth()->forgetGuards();

        $event->forceFill(['status' => 'draft'])->save();
        $this->get($address)->assertNotFound();
    }

    public function test_the_form_asks_only_what_fits(): void
    {
        $fields = collect(EventForms::details()['fields'])->keyBy('id');
        $this->assertSame(['url' => '/events/manage/options/booking', 'hideWhenEmpty' => true], $fields['booking_mode']['optionsFrom']);
        $here = ['field' => 'booking_mode', 'equals' => ['own', '']];
        foreach (['features_section', 'features', 'limit_places', 'paid', 'is_paid', 'feedback', 'feedback_enabled', 'feedback_anonymous'] as $id) {
            $this->assertSame($here, $fields[$id]['showWhen'], $id);
        }
        foreach (['food', 'meal_mode', 'venue_arrangement', 'online_url'] as $id) {
            $this->assertContains($here, $fields[$id]['showWhen'], $id);
        }
        foreach (['registration_open', 'registration_opens_at', 'registration_closes_at'] as $id) {
            $this->assertArrayNotHasKey('showWhen', $fields[$id], $id);
        }
        // Asked in the first step, Basics: it decides what the others ask. The link is tried on the Review step.
        $ids = $fields->keys()->all();
        $this->assertSame(['basics', 'title', 'organisation_id', 'type', 'description', 'booking_mode', 'booking_url', 'booking_label', 'booking_price_text', 'when'], array_slice($ids, 0, 10));
        $this->assertGreaterThan(array_search('publish', $ids, true), array_search('booking_preview', $ids, true));
    }
}
