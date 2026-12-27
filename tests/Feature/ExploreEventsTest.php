<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\ConfProvider;

/**
 * The events anyone may find: /explore/events and /api/event/v1/public/events (the apps).
 * Public: everyone. Members-only: members of that organisation only. Drafts: never.
 */
class ExploreEventsTest extends TestCase
{
    private const API = '/api/event/v1/public/events';

    private function titles($response): array
    {
        return collect($response->json('response_schema.data'))->pluck('title')->all();
    }

    public function test_signed_out_people_find_only_public_published_events(): void
    {
        $org = $this->makeOrganisation();
        $this->makeEvent($org, ['title' => 'Open Meetup', 'visibility' => Event::VISIBILITY_PUBLIC]);
        $this->makeEvent($org, ['title' => 'Members Dinner', 'visibility' => Event::VISIBILITY_MEMBERS]);
        $this->makeEvent($org, ['title' => 'Draft Party', 'visibility' => Event::VISIBILITY_PUBLIC, 'status' => Event::STATUS_DRAFT]);

        $response = $this->getJson(self::API)->assertOk()
            ->assertJsonPath('response_schema.meta.pagination.total', 1);
        $this->assertSame(['Open Meetup'], $this->titles($response));
        $card = $response->json('response_schema.data.0');
        $this->assertSame('Free', $card['price_label']);
        $this->assertSame(route('events.public', $card['uid']), $card['url']);
        $this->assertStringEndsWith('Z', $card['starts_at'], 'times are UTC');

        $this->get('/explore/events')->assertOk()
            ->assertSee('Open Meetup')->assertDontSee('Members Dinner')->assertDontSee('Draft Party')
            ->assertSee('og:title', false)->assertSee('id="ev-card-template"', false);
    }

    public function test_members_also_find_their_organisations_members_only_events_and_others_do_not(): void
    {
        $ours = $this->makeOrganisation('Ours');
        $theirs = $this->makeOrganisation('Theirs');
        $this->makeEvent($ours, ['title' => 'Our Dinner']);
        $this->makeEvent($theirs, ['title' => 'Their Dinner']);
        $member = $this->memberOf($ours);

        // The website (session) and an app (Bearer token) see the same.
        $this->actingAs($member)->get('/explore/events')->assertOk()->assertSee('Our Dinner')->assertDontSee('Their Dinner');
        $this->app['auth']->forgetGuards();
        $token = $member->createToken('Phone')->plainTextToken;
        $response = $this->withHeader('Authorization', 'Bearer '.$token)->getJson(self::API)->assertOk();
        $this->assertSame(['Our Dinner'], $this->titles($response));
        $this->assertSame(route('events.show', $response->json('response_schema.data.0.uid')), $response->json('response_schema.data.0.url'));

        // One event: a members-only one is "not found" to anyone else.
        $dinner = Event::query()->where('title', 'Our Dinner')->firstOrFail();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson(self::API.'/'.$dinner->uid)->assertOk()
            ->assertJsonPath('response_schema.data.title', 'Our Dinner');
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => ''])->getJson(self::API.'/'.$dinner->uid)->assertNotFound();
    }

    public function test_filters_when_mode_price_and_search(): void
    {
        $org = $this->makeOrganisation('Riverside Club');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($org, $public + ['title' => 'Hall Concert', 'location_type' => Event::LOCATION_IN_PERSON, 'venue' => 'Town Hall']);
        $this->makeEvent($org, $public + ['title' => 'Web Talk', 'location_type' => Event::LOCATION_ONLINE, 'starts_at' => now()->addDays(2)]);
        $this->makeEvent($org, $public + ['title' => 'Both Ways', 'location_type' => Event::LOCATION_HYBRID, 'venue' => 'Library', 'starts_at' => now()->addDays(3)]);
        $this->makeEvent($org, $public + ['title' => 'Last Year Gala', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHours(3)]);

        // Upcoming (the default): soonest first; past ones only under "past".
        $this->assertSame(['Web Talk', 'Both Ways', 'Hall Concert'], $this->titles($this->getJson(self::API)));
        $this->assertSame(['Last Year Gala'], $this->titles($this->getJson(self::API.'?when=past')));
        // In person: in person or both; online: online or both.
        $this->assertSame(['Both Ways', 'Hall Concert'], $this->titles($this->getJson(self::API.'?mode=in_person')));
        $this->assertSame(['Web Talk', 'Both Ways'], $this->titles($this->getJson(self::API.'?mode=online')));
        $this->assertSame([], $this->titles($this->getJson(self::API.'?price=paid')));
        // Search: title, venue, organiser.
        $this->assertSame(['Hall Concert'], $this->titles($this->getJson(self::API.'?q=town')));
        $this->assertCount(3, $this->titles($this->getJson(self::API.'?q=riverside')));
        $this->assertSame('Library · and online', $this->getJson(self::API.'?q=both')->json('response_schema.data.0.where_label'));

        $this->getJson(self::API.'?when=someday')->assertStatus(422);
        // The page ignores a wrong value instead of refusing it.
        $this->get('/explore/events?when=someday&q=town')->assertOk()->assertSee('Hall Concert')->assertDontSee('Web Talk');
    }

    public function test_this_week_and_from_your_communities(): void
    {
        $ours = $this->makeOrganisation('Ours');
        $theirs = $this->makeOrganisation('Theirs');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($ours, $public + ['title' => 'Soon Supper', 'starts_at' => now()->addDays(2)]);
        $this->makeEvent($theirs, $public + ['title' => 'Later Walk', 'starts_at' => now()->addDays(20)]);

        // This week: the next 7 days.
        $this->assertSame(['Soon Supper'], $this->titles($this->getJson(self::API.'?when=week')));

        // From your communities: only the organisations the viewer belongs to.
        $member = $this->memberOf($ours);
        $this->assertSame(['Soon Supper'], $this->titles($this->actingAs($member)->getJson(self::API.'?mine=1')));
        $this->assertSame([], $this->titles($this->actingAs($this->makeUser())->getJson(self::API.'?mine=1')));
    }

    public function test_the_home_page_shows_the_banner_and_rows_and_a_filtered_page_only_the_grid(): void
    {
        $org = $this->makeOrganisation('Ours');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($org, $public + ['title' => 'Soon Supper', 'starts_at' => now()->addDays(2)]);
        $this->makeEvent($org, $public + ['title' => 'Old Gala', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHours(3)]);

        $this->get('/explore/events')->assertOk()
            ->assertSee('id="feature-track"', false)
            ->assertSeeInOrder(['This week', 'Soon Supper', 'All events', 'Past events', 'Old Gala'])
            ->assertDontSee('From your communities'); // signed out
        $this->actingAs($this->memberOf($org))->get('/explore/events')->assertOk()->assertSee('From your communities');

        // A search or a filter: the person came for the grid, so no banner and no rows.
        $this->get('/explore/events?q=supper')->assertOk()
            ->assertSee('Soon Supper')->assertDontSee('id="feature-track"', false)->assertDontSee('Past events');
    }

    public function test_pages_and_the_viewers_own_registrations(): void
    {
        $org = $this->makeOrganisation();
        foreach (range(1, 14) as $i) {
            $this->makeEvent($org, ['title' => "Talk {$i}", 'visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => now()->addDays($i)]);
        }
        $this->getJson(self::API)->assertJsonCount(12, 'response_schema.data')->assertJsonPath('response_schema.meta.pagination.has_more', true);
        $this->getJson(self::API.'?page=2')->assertJsonCount(2, 'response_schema.data')->assertJsonPath('response_schema.meta.pagination.has_more', false);

        $user = $this->makeUser();
        $talk = Event::query()->where('title', 'Talk 1')->firstOrFail();
        EventRegistration::create(['event_id' => $talk->id, 'user_id' => $user->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);
        $this->actingAs($user)->getJson(self::API)->assertJsonPath('response_schema.data.0.registered', true)
            ->assertJsonPath('response_schema.data.1.registered', false);
        $this->getJson(self::API.'/'.$talk->uid)->assertOk()
            ->assertJsonPath('response_schema.data.registration_status', EventRegistration::STATUS_REGISTERED)
            ->assertJsonPath('response_schema.data.going', 1);
    }

    public function test_a_registration_waiting_for_payment_says_pay_now_not_going(): void
    {
        $org = $this->makeOrganisation();
        $meet = $this->makeEvent($org, ['title' => 'Meet', 'visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => now()->addDays(3)]);
        $talk = $this->makeEvent($org, ['title' => 'Talk', 'visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => now()->addDays(4)]);
        $user = $this->makeUser();
        $waiting = EventRegistration::create(['event_id' => $meet->id, 'user_id' => $user->id, 'status' => EventRegistration::STATUS_AWAITING_PAYMENT, 'guests' => 0]);
        EventRegistration::create(['event_id' => $talk->id, 'user_id' => $user->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);

        $this->actingAs($user)->getJson(self::API)
            ->assertJsonPath('response_schema.data.0.title', 'Meet')
            ->assertJsonPath('response_schema.data.0.registered', true)
            ->assertJsonPath('response_schema.data.0.registration_status', EventRegistration::STATUS_AWAITING_PAYMENT)
            ->assertJsonPath('response_schema.data.0.to_pay', true)
            ->assertJsonPath('response_schema.data.1.registration_status', EventRegistration::STATUS_REGISTERED)
            ->assertJsonPath('response_schema.data.1.to_pay', false);
        $this->getJson(self::API.'/'.$meet->uid)->assertOk()
            ->assertJsonPath('response_schema.data.to_pay', true)
            ->assertJsonPath('response_schema.data.my_registration_uid', $waiting->uid);
        // The website's card shows its Pay now tag (not hidden) for that event.
        $this->assertMatchesRegularExpression('/data-f="to-pay"\s*>/', $this->get('/explore/events')->assertOk()->getContent());
    }

    public function test_how_often_one_address_may_ask_is_a_setting(): void
    {
        $this->getJson(self::API)->assertOk()->assertHeader('X-RateLimit-Limit', '1500');
        ConfProvider::from(Module::EVENT)->update(['public_requests_per_minute' => 75]);
        $this->getJson(self::API)->assertOk()->assertHeader('X-RateLimit-Limit', '75');
    }
}
