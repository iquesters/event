<?php

namespace Iquesters\Event\Tests\Feature;

use Carbon\Carbon;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;

/**
 * The public list's filter sheet: when (in the viewer's zone), type, city, organiser,
 * availability, the order, and the counts per option (/api/event/v1/public/events/facets).
 */
class EventFiltersTest extends TestCase
{
    private const API = '/api/event/v1/public/events';

    protected function setUp(): void
    {
        parent::setUp();
        // Wednesday 9 December 2026, 10:00 in India (04:30 UTC).
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00', 'Asia/Kolkata')->utc());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function titles($response): array
    {
        return collect($response->assertOk()->json('response_schema.data'))->pluck('title')->all();
    }

    /** An event at a wall-clock time in India. */
    private function at(string $local): Carbon
    {
        return Carbon::parse($local, 'Asia/Kolkata')->utc();
    }

    public function test_when_uses_the_viewers_own_days(): void
    {
        $org = $this->makeOrganisation();
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($org, $public + ['title' => 'Tonight', 'starts_at' => $this->at('2026-12-09 19:00')]);
        $this->makeEvent($org, $public + ['title' => 'Thursday', 'starts_at' => $this->at('2026-12-10 09:00')]);
        // 2 a.m. on the 10th in India is still the evening of the 9th in London.
        $this->makeEvent($org, $public + ['title' => 'Late Call', 'starts_at' => $this->at('2026-12-10 02:00')]);
        $this->makeEvent($org, $public + ['title' => 'Saturday', 'starts_at' => $this->at('2026-12-12 08:00')]);
        $this->makeEvent($org, $public + ['title' => 'Sunday Night', 'starts_at' => $this->at('2026-12-13 23:00')]);
        $this->makeEvent($org, $public + ['title' => 'Next Monday', 'starts_at' => $this->at('2026-12-14 09:00')]);
        $this->makeEvent($org, $public + ['title' => 'New Year', 'starts_at' => $this->at('2027-01-01 18:00')]);
        // Started yesterday, still on: counts for today.
        $this->makeEvent($org, $public + ['title' => 'Book Fair', 'starts_at' => $this->at('2026-12-08 10:00'), 'ends_at' => $this->at('2026-12-11 18:00')]);

        $tz = '&tz=Asia/Kolkata';
        $this->assertSame(['Book Fair', 'Tonight'], $this->titles($this->getJson(self::API.'?when=today'.$tz)));
        $this->assertSame(['Book Fair', 'Late Call', 'Thursday'], $this->titles($this->getJson(self::API.'?when=tomorrow'.$tz)));
        $this->assertSame(['Saturday', 'Sunday Night'], $this->titles($this->getJson(self::API.'?when=weekend'.$tz)));
        $this->assertSame(['Book Fair', 'Tonight', 'Late Call', 'Thursday', 'Saturday', 'Sunday Night', 'Next Monday'], $this->titles($this->getJson(self::API.'?when=month'.$tz)));
        // A date range (the viewer's days).
        $this->assertSame(['Saturday', 'Sunday Night', 'Next Monday'], $this->titles($this->getJson(self::API.'?from=2026-12-12&to=2026-12-14'.$tz)));
        // The same list for someone in London: Late Call is tonight for them.
        $this->assertSame(['Book Fair', 'Tonight', 'Late Call'], $this->titles($this->getJson(self::API.'?when=today&tz=Europe/London')));

        $this->getJson(self::API.'?from=2026-12-14&to=2026-12-12')->assertStatus(422);
        $this->getJson(self::API.'?from=14-12-2026')->assertStatus(422);
    }

    public function test_an_event_today_with_no_end_time_can_still_be_registered_for_after_it_starts(): void
    {
        $this->travelTo(now()->setTime(11, 0));
        $club = $this->makeOrganisation('Riverside Club');
        $this->makeEvent($club, ['visibility' => Event::VISIBILITY_PUBLIC, 'title' => 'Morning Talk', 'starts_at' => now()->setTime(10, 0), 'ends_at' => null]);
        $this->makeEvent($club, ['visibility' => Event::VISIBILITY_PUBLIC, 'title' => 'Yesterday', 'starts_at' => now()->subDay()->setTime(10, 0), 'ends_at' => null]);

        // Open until the end of its day (as its page says), so it is still listed: yesterday's isn't.
        $this->assertSame(['Morning Talk'], $this->titles($this->getJson(self::API.'?available=1')));
    }

    public function test_type_city_organiser_and_availability(): void
    {
        $ours = $this->makeOrganisation('Riverside Club');
        $theirs = $this->makeOrganisation('Lakeside Runners');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($ours, $public + ['title' => 'Reunion', 'type' => 'Reunion', 'city' => 'Kolkata', 'starts_at' => now()->addDays(3)]);
        $this->makeEvent($ours, $public + ['title' => 'Seminar', 'type' => 'Seminar', 'location_type' => Event::LOCATION_ONLINE, 'starts_at' => now()->addDays(4)]);
        $this->makeEvent($theirs, $public + ['title' => 'Run', 'type' => 'Sports', 'city' => 'Mumbai', 'starts_at' => now()->addDays(5)]);
        $full = $this->makeEvent($theirs, $public + ['title' => 'Full Run', 'type' => 'Sports', 'city' => 'Mumbai', 'capacity' => 1, 'starts_at' => now()->addDays(6)]);
        $this->makeEvent($theirs, $public + ['title' => 'Closed Run', 'type' => 'Sports', 'city' => 'Mumbai', 'registration_open' => false, 'starts_at' => now()->addDays(7)]);
        EventRegistration::create(['event_id' => $full->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);

        $this->assertSame(['Seminar', 'Run', 'Full Run', 'Closed Run'], $this->titles($this->getJson(self::API.'?type=Seminar,Sports')));
        $this->assertSame(['Reunion'], $this->titles($this->getJson(self::API.'?city[]=Kolkata')));
        $this->assertSame(['Reunion', 'Seminar'], $this->titles($this->getJson(self::API.'?organisation='.$ours->uid)));
        // Can still register: not full, registration open.
        $this->assertSame(['Reunion', 'Seminar', 'Run'], $this->titles($this->getJson(self::API.'?available=1')));
        // Cards carry the city and type; online events have no city.
        $cards = collect($this->getJson(self::API)->json('response_schema.data'))->keyBy('title');
        $this->assertSame('Kolkata', $cards['Reunion']['city']);
        $this->assertSame('Sports', $cards['Run']['type']);
        $this->assertNull($cards['Seminar']['city']);

        // With one organiser chosen, the sheet still counts the others (to switch or add one).
        $organisers = collect($this->getJson(self::API.'/facets?organisation='.$ours->uid)->json('response_schema.data.sections'))->firstWhere('key', 'organisation')['options'];
        $this->assertSame([2, 3], [collect($organisers)->firstWhere('value', $ours->uid)['count'], collect($organisers)->firstWhere('value', $theirs->uid)['count']]);
    }

    public function test_sort_popular_and_newest(): void
    {
        $org = $this->makeOrganisation();
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $quiet = $this->makeEvent($org, $public + ['title' => 'Quiet', 'starts_at' => now()->addDays(2)]);
        $busy = $this->makeEvent($org, $public + ['title' => 'Busy', 'starts_at' => now()->addDays(5)]);
        Carbon::setTestNow(now()->addMinute());
        $this->makeEvent($org, $public + ['title' => 'Added Last', 'starts_at' => now()->addDays(9)]);
        EventRegistration::create(['event_id' => $busy->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 3]);
        EventRegistration::create(['event_id' => $quiet->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);

        $this->assertSame(['Quiet', 'Busy', 'Added Last'], $this->titles($this->getJson(self::API)));
        $this->assertSame(['Busy', 'Quiet', 'Added Last'], $this->titles($this->getJson(self::API.'?sort=popular')));
        $this->assertSame('Added Last', $this->titles($this->getJson(self::API.'?sort=newest'))[0]);
        $this->getJson(self::API.'?sort=cheapest')->assertStatus(422);
    }

    public function test_test_organisations_events_come_last_in_every_order(): void
    {
        if (! method_exists(\Iquesters\Organisation\Support\PublicOrganisations::class, 'testLast')) {
            $this->markTestSkipped('Needs organisation 2.9.');
        }
        $test = $this->makeOrganisation('Test Club');
        $test->metas()->create(['meta_key' => 'is_test', 'meta_value' => '1', 'status' => 'active']);
        $real = $this->makeOrganisation('Real Club');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($real, $public + ['title' => 'Real Late', 'starts_at' => now()->addDays(20)]);
        $this->makeEvent($real, $public + ['title' => 'Real Soon', 'starts_at' => now()->addDays(10)]);
        Carbon::setTestNow(now()->addMinute());
        $busy = $this->makeEvent($test, $public + ['title' => 'Dummy', 'starts_at' => now()->addDay()]);
        EventRegistration::create(['event_id' => $busy->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 3]);

        $this->assertSame(['Real Soon', 'Real Late', 'Dummy'], $this->titles($this->getJson(self::API)));
        foreach (['popular', 'newest'] as $sort) {
            $this->assertSame('Dummy', $this->titles($this->getJson(self::API.'?sort='.$sort))[2], $sort);
        }
        $this->assertSame(['Dummy'], $this->titles($this->getJson(self::API.'?per_page=2&page=2')));
    }

    public function test_facets_count_each_option_with_the_other_filters(): void
    {
        $org = $this->makeOrganisation('Riverside Club');
        $public = ['visibility' => Event::VISIBILITY_PUBLIC];
        $this->makeEvent($org, $public + ['title' => 'Reunion', 'type' => 'Reunion', 'city' => 'Kolkata', 'starts_at' => $this->at('2026-12-12 10:00')]);
        $this->makeEvent($org, $public + ['title' => 'Paid Gala', 'type' => 'Reunion', 'city' => 'Kolkata', 'is_paid' => true, 'starts_at' => now()->addDays(20)]);
        $this->makeEvent($org, $public + ['title' => 'Run', 'type' => 'Sports', 'city' => 'Mumbai', 'starts_at' => now()->addDays(2)]);
        // Members-only: never counted for someone outside.
        $this->makeEvent($org, ['title' => 'Secret', 'type' => 'Sports', 'city' => 'Mumbai', 'starts_at' => now()->addDays(2)]);

        $facets = $this->getJson(self::API.'/facets?city=Kolkata&tz=Asia/Kolkata')->assertOk()->json('response_schema.data');
        $this->assertSame(2, $facets['total']);
        $sections = collect($facets['sections'])->keyBy('key');
        $count = fn (string $key, string $value) => collect($sections[$key]['options'])->firstWhere('value', $value)['count'] ?? null;

        // City counts ignore the city filter itself (so one can switch), the others apply it.
        $this->assertSame(2, $count('city', 'Kolkata'));
        $this->assertSame(1, $count('city', 'Mumbai'));
        $this->assertSame(1, $count('price', 'free'));
        $this->assertSame(1, $count('price', 'paid'));
        $this->assertSame(2, $count('type', 'Reunion'));
        $this->assertNull($count('type', 'Sports'));
        $this->assertSame(1, $count('when', 'weekend'));
        $this->assertSame(2, $count('organisation', $org->uid));
        $this->assertTrue($sections['type']['multiple']);
        $this->assertFalse($sections['price']['multiple']);
    }
}
