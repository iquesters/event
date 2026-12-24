<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Tests\TestCase;

/** Manage events: the event created last comes first, until a column is chosen. */
class ManageEventsOrderTest extends TestCase
{
    public function test_the_event_created_last_is_first(): void
    {
        $club = $this->makeOrganisation('Alpha Club');
        $admin = $this->memberOf($club, 'admin');
        // Title => [created days ago, starts in days]
        foreach (['Beta Talk' => [3, 30], 'Alpha Walk' => [1, 5], 'Gamma Meet' => [2, 60]] as $title => [$ago, $in]) {
            $event = Event::create(['organisation_id' => $club->id, 'title' => $title, 'status' => 'published', 'visibility' => 'public', 'starts_at' => now()->addDays($in), 'venue' => 'Hall']);
            $event->forceFill(['created_at' => now()->subDays($ago)])->save();
        }

        $titles = fn (string $query = '') => array_column($this->actingAs($admin)->getJson('/events/manage/data'.$query)->assertOk()->json('response_schema.data'), 'title');
        $this->assertSame(['Alpha Walk', 'Gamma Meet', 'Beta Talk'], $titles());
        $this->assertSame(['Gamma Meet', 'Beta Talk', 'Alpha Walk'], $titles('?sort=-when'));
        $this->assertSame(['Alpha Walk', 'Beta Talk', 'Gamma Meet'], $titles('?sort=title'));
    }
}
