<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;

class EventCheckInTest extends TestCase
{
    public function test_organisers_check_people_in_once_and_can_undo(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $ann = $this->memberOf($organisation);
        $pass = $event->registrations()->create(['user_id' => $ann->id, 'status' => 'registered', 'guests' => 2]);
        $other = $event->registrations()->create(['user_id' => $this->memberOf($organisation)->id, 'status' => 'registered']);

        $this->actingAs($this->memberOf($organisation, 'admin'));
        $this->get("/events/manage/{$event->uid}/attendees")->assertOk()->assertSee(route('events.manage.check-in', $event->uid), false);
        $this->get("/events/manage/{$event->uid}/check-in")->assertOk()->assertSee('Scan passes with the camera')->assertSee('0</span> of <span data-ci="expected">4', false);

        // The QR holds the code; a lower-case or linked code works too.
        $this->postJson("/events/manage/{$event->uid}/check-in", ['code' => 'https://example.com/r/'.strtolower($pass->uid)])
            ->assertOk()
            ->assertJsonPath('result', 'checked_in')
            ->assertJsonPath('registration.people', 3)
            ->assertJsonPath('counts', ['checked_in' => 3, 'expected' => 4]);
        $this->assertNotNull($pass->fresh()->checked_in_at);

        // Scanned again: says when, changes nothing.
        $this->postJson("/events/manage/{$event->uid}/check-in", ['code' => $pass->uid])
            ->assertOk()->assertJsonPath('result', 'already');

        $this->postJson("/events/manage/{$event->uid}/check-in/undo", ['code' => $pass->uid])
            ->assertOk()->assertJsonPath('result', 'undone')->assertJsonPath('counts.checked_in', 0);
        $this->assertNull($pass->fresh()->checked_in_at);
        $this->assertNull($other->fresh()->checked_in_at);
    }

    public function test_unpaid_other_event_and_unknown_passes_are_turned_away(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $elsewhere = $this->makeEvent($organisation, ['title' => 'Another']);
        $unpaid = $event->registrations()->create(['user_id' => $this->memberOf($organisation)->id, 'status' => EventRegistration::STATUS_AWAITING_PAYMENT]);
        $foreign = $elsewhere->registrations()->create(['user_id' => $this->memberOf($organisation)->id, 'status' => 'registered']);

        $this->actingAs($this->memberOf($organisation, 'admin'));
        $url = "/events/manage/{$event->uid}/check-in";
        $this->postJson($url, ['code' => $unpaid->uid])->assertStatus(422)->assertJsonPath('result', 'not_confirmed')
            ->assertJsonPath('message', 'Not paid yet: '.$unpaid->displayName().' still has to pay.');
        $this->postJson($url, ['code' => $foreign->uid])->assertStatus(422)->assertJsonPath('result', 'other_event')->assertJsonPath('registration', null);
        $this->postJson($url, ['code' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'])->assertStatus(422)->assertJsonPath('result', 'not_found');
        $this->postJson($url, ['code' => 'nonsense'])->assertStatus(422)->assertJsonPath('result', 'not_found');

        $this->assertNull($unpaid->fresh()->checked_in_at);
        $this->assertNull($foreign->fresh()->checked_in_at);
    }

    public function test_only_the_event_managers_may_check_in(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $pass = $event->registrations()->create(['user_id' => $this->memberOf($organisation)->id, 'status' => 'registered']);

        // A plain member, or another organisation's admin.
        foreach ([$this->memberOf($organisation), $this->memberOf($this->makeOrganisation('Others'), 'admin')] as $user) {
            $this->actingAs($user);
            $this->assertContains($this->get("/events/manage/{$event->uid}/check-in")->getStatusCode(), [403, 404]);
            $status = $this->postJson("/events/manage/{$event->uid}/check-in", ['code' => $pass->uid])->getStatusCode();
            $this->assertContains($status, [403, 404]);
        }
        $this->assertNull($pass->fresh()->checked_in_at);
    }
}
