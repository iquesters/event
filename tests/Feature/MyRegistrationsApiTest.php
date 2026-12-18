<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Laravel\Sanctum\Sanctum;

/** My events for the apps: /api/event/v1/me/registrations (upcoming, past, one with its pass). */
class MyRegistrationsApiTest extends TestCase
{
    public function test_signed_out_is_refused(): void
    {
        $this->getJson('/api/event/v1/me/registrations')->assertUnauthorized();
    }

    public function test_upcoming_and_past_only_mine_with_the_pass(): void
    {
        $org = $this->makeOrganisation();
        $me = $this->makeUser();
        $later = $this->makeEvent($org, ['title' => 'Later Gala', 'starts_at' => now()->addDays(20)]);
        $soon = $this->makeEvent($org, ['title' => 'Soon Talk', 'starts_at' => now()->addDays(2), 'location_type' => Event::LOCATION_ONLINE, 'online_url' => 'https://meet.example.com/x']);
        $old = $this->makeEvent($org, ['title' => 'Old Picnic', 'starts_at' => now()->subMonth(), 'ends_at' => now()->subMonth()->addHours(3)]);
        $dropped = $this->makeEvent($org, ['title' => 'Dropped Walk', 'starts_at' => now()->addDays(5)]);

        $waiting = EventRegistration::create(['event_id' => $later->id, 'user_id' => $me->id, 'status' => EventRegistration::STATUS_AWAITING_PAYMENT, 'guests' => 1]);
        $going = EventRegistration::create(['event_id' => $soon->id, 'user_id' => $me->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);
        $went = EventRegistration::create(['event_id' => $old->id, 'user_id' => $me->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);
        EventRegistration::create(['event_id' => $dropped->id, 'user_id' => $me->id, 'status' => EventRegistration::STATUS_CANCELLED, 'guests' => 0]);
        $theirs = EventRegistration::create(['event_id' => $soon->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 0]);

        Sanctum::actingAs($me);
        // Upcoming: soonest first; a cancelled registration isn't there.
        $rows = $this->getJson('/api/event/v1/me/registrations')->assertOk()->json('response_schema.data');
        $this->assertSame([$going->uid, $waiting->uid], array_column($rows, 'uid'));
        $this->assertSame(['Confirmed', $going->uid, 'Soon Talk', true], [$rows[0]['status_label'], $rows[0]['pass_code'], $rows[0]['event']['title'], $rows[0]['event']['registered']]);
        // Waiting for payment: no pass yet.
        $this->assertSame(['Awaiting payment', true, 2, null], [$rows[1]['status_label'], $rows[1]['to_pay'], $rows[1]['people_count'], $rows[1]['pass_code']]);

        // Past: latest first.
        $past = $this->getJson('/api/event/v1/me/registrations?when=past')->assertOk()->json('response_schema.data');
        $this->assertSame([$went->uid], array_column($past, 'uid'));

        // One: the join link only once confirmed, for an online event.
        $one = $this->getJson('/api/event/v1/me/registrations/'.$going->uid)->assertOk()->json('response_schema.data');
        $this->assertSame('https://meet.example.com/x', $one['join_url']);
        $this->assertNull($this->getJson('/api/event/v1/me/registrations/'.$waiting->uid)->json('response_schema.data.join_url'));

        // Someone else's: not found.
        $this->getJson('/api/event/v1/me/registrations/'.$theirs->uid)->assertNotFound();
    }
}
