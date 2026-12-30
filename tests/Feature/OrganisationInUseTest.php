<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** An organisation with an event that is not over yet stays active, and an inactive one publishes none. */
class OrganisationInUseTest extends TestCase
{
    private Organisation $club;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EventSeeder::class);
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->actingAs($this->makeUser('super-admin'));
    }

    private function close()
    {
        return $this->putJson("/organisations/{$this->club->uid}", ['name' => 'Alpha Club', 'status' => 'inactive']);
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Book Fair', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addWeek()->format('Y-m-d\TH:i'), 'ends_at' => now()->addWeek()->addHours(3)->format('Y-m-d\TH:i'),
            'venue' => 'Town Hall', 'registration_open' => true,
        ];
    }

    public function test_it_cant_be_made_inactive_while_an_event_is_not_over(): void
    {
        $running = $this->makeEvent($this->club, ['title' => 'Annual Meet', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
        $this->close()->assertStatus(422)
            ->assertJsonPath('errors.status.0', "Alpha Club can't be made inactive. It has an event that is not over yet: Annual Meet. Cancel the event first, or wait until it is over.");

        foreach (['Book Fair', 'Quiz', 'Picnic'] as $i => $title) {
            $this->makeEvent($this->club, ['title' => $title, 'starts_at' => now()->addDays($i + 1), 'ends_at' => now()->addDays($i + 1)->addHour()]);
        }
        $this->close()->assertStatus(422)
            ->assertJsonPath('errors.status.0', "Alpha Club can't be made inactive. It has 4 events that are not over yet: Annual Meet, Book Fair, Quiz and 1 more. Cancel them first, or wait until they are over.");
        $this->assertSame('active', $this->club->fresh()->status);

        // Over or cancelled: no longer in the way. Nor are drafts, or another organisation's events.
        $running->update(['ends_at' => now()->subMinute()]);
        Event::query()->whereKeyNot($running->id)->update(['status' => Event::STATUS_CANCELLED]);
        $this->makeEvent($this->club, ['title' => 'Idea', 'status' => Event::STATUS_DRAFT]);
        $this->makeEvent($this->makeOrganisation('Beta Club'), ['title' => 'Theirs']);
        $this->close()->assertOk();
        $this->assertSame('inactive', $this->club->fresh()->status);
    }

    public function test_an_inactive_one_publishes_no_event_but_its_events_are_managed(): void
    {
        $over = $this->makeEvent($this->club, ['title' => 'Last year', 'starts_at' => now()->subYear(), 'ends_at' => now()->subYear()->addHour()]);
        $this->club->update(['status' => 'inactive']);
        $why = 'Alpha Club is inactive. Make it active first, then publish the event.';

        // A super-admin still finds and opens its events.
        $this->assertSame(['Last year'], array_column($this->getJson('/events/manage/data')->assertOk()->json('response_schema.data'), 'title'));
        $this->getJson("/events/manage/data/{$over->uid}")->assertOk();

        $this->postJson('/events/manage', $this->form())->assertStatus(422)->assertJsonPath('errors.status.0', $why);
        $this->assertSame(1, Event::query()->count());

        // A draft is fine, publishing it is not; nor is moving an old event to a coming date.
        $this->postJson('/events/manage', $this->form(['status' => 'draft']))->assertCreated();
        $draft = Event::query()->where('title', 'Book Fair')->sole();
        $this->putJson("/events/manage/{$draft->uid}", $this->form())->assertStatus(422)->assertJsonPath('errors.status.0', $why);
        $this->putJson("/events/manage/{$over->uid}", $this->form(['title' => 'Last year']))->assertStatus(422)->assertJsonPath('errors.status.0', $why);

        $this->club->update(['status' => 'active']);
        $this->putJson("/events/manage/{$draft->uid}", $this->form())->assertOk();
    }

    public function test_an_event_running_in_one_that_was_already_inactive_can_be_changed_and_cancelled(): void
    {
        $event = $this->makeEvent($this->club, ['title' => 'Book Fair', 'starts_at' => now()->addWeek(), 'ends_at' => now()->addWeek()->addHours(3)]);
        $this->club->update(['status' => 'inactive']);

        $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => 'Big Book Fair']))->assertOk();
        $this->putJson("/events/manage/{$event->uid}", $this->form(['title' => 'Big Book Fair', 'status' => 'cancelled']))->assertOk();
        $this->assertSame(['Big Book Fair', 'cancelled'], [$event->fresh()->title, $event->fresh()->status]);
    }
}
