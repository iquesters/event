<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCard;
use Iquesters\Event\Support\EventMenus;
use Iquesters\Event\Tests\TestCase;

/** Manage events: what an event's row and its opened record show (Support\EventCard), and its menus (Support\EventMenus). */
class EventCardTest extends TestCase
{
    public function test_an_event_in_the_list_and_opened(): void
    {
        $organisation = $this->makeOrganisation('Club');
        $admin = $this->memberOf($organisation, 'admin');
        $event = $this->makeEvent($organisation, ['title' => 'Open day', 'venue' => 'Town hall', 'address' => '5 Park Road', 'city' => 'Kolkata', 'capacity' => 50, 'maps_url' => 'https://maps.example/x']);
        EventRegistration::create(['event_id' => $event->id, 'user_id' => $this->makeUser('user')->id, 'status' => EventRegistration::STATUS_REGISTERED, 'guests' => 2]);
        $this->actingAs($admin);

        $row = $this->getJson('/events/manage/data')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['Published', 'published', 'Town hall, Kolkata', '1 registered', null], [$row['status_label'], $row['status_tone'], $row['place_label'], $row['registered_label'], $row['cover_url']]);
        $this->assertArrayNotHasKey('people_label', $row);

        $opened = fn () => $this->getJson("/events/manage/data/{$event->uid}")->assertOk()->json('response_schema.data');
        $record = $opened();
        $this->assertSame(['3', '50', 'People coming'], [$record['people_label'], $record['places_label'], $record['people_title']]);
        $this->assertSame(['Open', 'success'], [$record['registration_label'], $record['registration_tone']]);
        $this->assertSame(['5 Park Road, Kolkata', 'https://maps.example/x'], [$record['address_label'], $record['map_url']]);
        $this->assertSame([[], []], [$record['tickets_list'], $record['agenda_list']]);
        $this->assertSame(['In person', null], [$record['where_label'], $record['saved_venue_label']]);

        $event->update(['registration_open' => false, 'feedback_enabled' => true, 'location_type' => Event::LOCATION_ONLINE]);
        $record = $opened();
        $this->assertSame(['Registration is closed.', 'secondary', 'Online', null], [$record['registration_label'], $record['registration_tone'], $record['place_label'], $record['map_url']]);
        $this->assertContains('Feedback', $record['extras']);
        // The form's own values stay beside them.
        $this->assertSame('Town hall', $record['venue']);
    }

    public function test_the_menus_hold_only_what_the_event_has(): void
    {
        $event = $this->makeEvent($this->makeOrganisation('Club'), ['feedback_enabled' => false]);
        $labels = fn () => array_map(fn (array $items) => array_column($items, 'label'), EventMenus::of($event->fresh()));

        $menus = $labels();
        $this->assertSame(['Attendees', 'Crew', 'View'], array_keys($menus));
        $this->assertSame(['Attendees'], $menus['Attendees']);
        $this->assertContains('Copy crew link', $menus['Crew']);

        $event->update(['is_paid' => true, 'feedback_enabled' => true, 'feature_schedule' => true, 'feature_screens' => true]);
        $menus = $labels();
        $this->assertSame(['Attendees', 'Crew', 'Agenda', 'Feedback', 'View'], array_keys($menus));
        $this->assertContains('Free passes and codes', $menus['Attendees']);
        $this->assertSame(['Days and sessions', 'Run the agenda', 'Agenda screen'], $menus['Agenda']);
        $this->assertSame(['Feedback forms', 'Screen and feedback wall'], $menus['Feedback']);

        $event->update(['status' => Event::STATUS_DRAFT]);
        $menus = $labels();
        $this->assertArrayNotHasKey('View', $menus);
        $this->assertNotContains('Agenda screen', $menus['Agenda']);
    }

    public function test_another_module_adds_its_page_to_a_menu(): void
    {
        $event = $this->makeEvent($this->makeOrganisation('Club'), ['feedback_enabled' => false]);
        $entry = fn (string $label) => fn (Event $of) => $of->title === 'With photos' ? ['label' => $label, 'url' => 'https://example.test/'.$of->uid, 'icon' => 'images'] : null;
        EventMenus::add('Feedback', 'test-photos', $entry('Photos'));
        EventMenus::add('Feedback', 'test-photos', $entry('Photo screen'));
        try {
            $this->assertArrayNotHasKey('Feedback', EventMenus::of($event));
            $event->title = 'With photos';
            $this->assertSame([['label' => 'Photo screen', 'url' => 'https://example.test/'.$event->uid, 'icon' => 'images']], EventMenus::of($event)['Feedback']);
        } finally {
            EventMenus::add('Feedback', 'test-photos', fn () => null);
        }
    }

    public function test_an_event_booked_on_another_website_has_no_places_here(): void
    {
        $event = $this->makeEvent($this->makeOrganisation('Club'));
        $event->forceFill(['booking_mode' => Event::BOOKING_EXTERNAL, 'booking_url' => 'https://www.example.com/book', 'booking_label' => 'Book now', 'booking_price_text' => 'From ₹500'])->save();

        $this->assertSame('Booked on example.com', EventCard::row($event)['registered_label']);
        $details = EventCard::details($event);
        $this->assertSame([null, null, [], []], [$details['people_label'], $details['places_label'], $details['tickets_list'], $details['extras']]);
        $this->assertSame(['Book now', 'From ₹500'], [$details['button_label'], $details['price_text']]);
    }
}
