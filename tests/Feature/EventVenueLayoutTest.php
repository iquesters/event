<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\SeatLayout;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Organisation\Models\Organisation;

/** Any venue's real layout: blocks placed and turned on the plan, rows starting further in, straight rows, the stage anywhere. */
class EventVenueLayoutTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    private function data($response): array
    {
        return $response->json('response_schema.data') ?? $response->json('data');
    }

    /** An arena: a stand narrowing at the front and turned, straight side rows, tables; a second set-up. */
    private function venue(): EventVenue
    {
        $this->actingAs($this->admin)->postJson('/events/manage/venues', [
            'organisation_id' => $this->club->id, 'name' => 'Club Arena', 'zones' => [
                ['arrangement' => 'Concert', 'name' => 'Left stand', 'kind' => 'numbered', 'rows' => 'A-D: 8', 'row_offsets' => 'A: 2; B: 1', 'angle' => 25, 'category' => 'Silver'],
                ['arrangement' => 'Concert', 'name' => 'Floor', 'kind' => 'numbered', 'rows' => 'A-C: 12', 'curve' => 'straight', 'category' => 'Gold'],
                ['arrangement' => 'Concert', 'name' => 'Tables', 'kind' => 'tables', 'rows' => '1-4: 6', 'category' => 'VIP'],
                ['arrangement' => 'Dinner', 'name' => 'Hall', 'kind' => 'tables', 'rows' => '1-8: 8'],
            ],
        ])->assertCreated();
        auth()->forgetGuards();

        return EventVenue::query()->with('zones')->where('name', 'Club Arena')->sole();
    }

    public function test_rows_start_further_in_blocks_turn_and_rows_can_be_straight(): void
    {
        $venue = $this->venue();
        [$left, $floor] = $venue->zones->all();
        $this->assertSame([25, 'straight'], [$left->angle, $floor->curve]);
        $this->assertSame(['A' => 2, 'B' => 1], $left->layout()->rowOffsets);
        $this->assertSame(0, $left->layout()->offsetOf('C'));
        $this->assertSame(32, $left->capacity()); // starting further in doesn't take seats away

        // Rows the offsets can't be read for come back under their own box.
        $this->actingAs($this->admin)->postJson('/events/manage/venues', ['organisation_id' => $this->club->id, 'name' => 'Bad', 'zones' => [
            ['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4', 'row_offsets' => 'Z: 2'],
        ]])->assertStatus(422)->assertJsonValidationErrors('zones.0.row_offsets');
        $this->expectExceptionMessage('how many seats further in');
        SeatLayout::parse('A-B: 4', null, null, null, 'A: lots');
    }

    public function test_the_layout_editor_places_blocks_and_the_stage_and_the_seat_maps_show_them(): void
    {
        $venue = $this->venue();
        [$left, $floor, $tables, $hall] = $venue->zones->all();

        // The editor's data: every arrangement's blocks, nothing placed yet, no stage.
        $data = $this->data($this->actingAs($this->admin)->getJson("/events/manage/venues/{$venue->uid}/layout/data")->assertOk());
        $this->assertSame(['Concert', 'Dinner'], $data['arrangements']);
        $this->assertSame([null, null], [$data['zones'][0]['x'], $data['zones'][0]['y']]);
        $this->assertSame(25, $data['zones'][0]['angle']);
        $this->assertSame([2, 1, null], array_map(fn ($r) => $r['offset'] ?? null, array_slice($data['zones'][0]['rows'], 0, 3)));
        $this->assertSame([], $data['stages']);

        // Save: the Concert blocks where they were dragged (Tables left to place itself), a thrust stage.
        $save = fn (array $body) => $this->actingAs($this->admin)->putJson("/events/manage/venues/{$venue->uid}/layout", $body);
        $save([
            'arrangement' => 'Concert',
            'stage' => ['x' => 40, 'y' => 4, 'w' => 24, 'angle' => 0, 'shape' => 'thrust', 'label' => 'Main stage'],
            'zones' => [
                ['uid' => $left->uid, 'x' => 4.25, 'y' => 12, 'angle' => 30],
                ['uid' => $floor->uid, 'x' => 30, 'y' => 14, 'angle' => 0],
                ['uid' => $tables->uid, 'x' => null, 'y' => null],
            ],
        ])->assertOk()->assertJsonPath('message', 'Layout saved.');
        $this->assertSame([4.3, 12.0, 30], [$left->fresh()->pos_x, $left->fresh()->pos_y, $left->fresh()->angle]);
        $this->assertNull($floor->fresh()->angle);
        $this->assertFalse($tables->fresh()->isPlaced());
        $this->assertSame(['x' => 40.0, 'y' => 4.0, 'w' => 24.0, 'angle' => 0, 'shape' => 'thrust', 'label' => 'Main stage'], $venue->fresh()->stage('Concert'));
        $this->assertNull($venue->fresh()->stage('Dinner'));

        // Another arrangement's block, a shape there isn't, an arrangement there isn't: refused.
        $save(['arrangement' => 'Concert', 'zones' => [['uid' => $hall->uid, 'x' => 1, 'y' => 1]]])->assertStatus(422)->assertJsonValidationErrors('zones.0.uid');
        $save(['arrangement' => 'Concert', 'stage' => ['x' => 1, 'y' => 1, 'shape' => 'round'], 'zones' => []])->assertStatus(422)->assertJsonValidationErrors('stage.shape');
        $save(['arrangement' => 'Ballroom', 'zones' => []])->assertStatus(422)->assertJsonValidationErrors('arrangement');
        // Only venues of the organisations managed.
        $this->actingAs($this->memberOf($this->makeOrganisation('Beta Club'), 'admin'))->putJson("/events/manage/venues/{$venue->uid}/layout", ['arrangement' => 'Concert', 'zones' => []])->assertNotFound();

        // Saving the venue form again (it doesn't send places) keeps them.
        $form = $this->data($this->actingAs($this->admin)->getJson("/events/manage/venues/data/{$venue->uid}")->assertOk());
        $this->actingAs($this->admin)->putJson("/events/manage/venues/{$venue->uid}", $form)->assertOk();
        $this->assertSame([4.3, 12.0, 30], [$left->fresh()->pos_x, $left->fresh()->pos_y, $left->fresh()->angle]);

        // An event's seat map (the app's and the website's): the places, the angle, straight rows, the stage.
        $this->actingAs($this->admin)->postJson('/events/manage', [
            'organisation_id' => $this->club->id, 'title' => 'Arena Night', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Club Arena', 'registration_open' => true,
            'features' => ['venue'], 'venue_id' => $venue->id, 'venue_arrangement' => 'Concert',
        ])->assertCreated();
        $event = Event::query()->where('title', 'Arena Night')->sole();
        $map = $this->data($this->getJson('/api/event/v1/public/events/'.$event->uid.'/seats')->assertOk());
        $this->assertSame(['Left stand', 'Floor', 'Tables'], array_column($map['zones'], 'name'));
        $this->assertEquals([[4.3, 12, 30, null], [30, 14, null, 'straight'], [null, null, null, null]], array_map(fn ($z) => [$z['x'], $z['y'], $z['angle'], $z['curve']], $map['zones']));
        $this->assertSame('thrust', $map['stage']['shape']);
        $this->assertSame([2, 1], [$map['zones'][0]['rows'][0]['offset'], $map['zones'][0]['rows'][1]['offset']]);

        // The stage taken away again: at the front.
        $save(['arrangement' => 'Concert', 'stage' => null, 'zones' => []])->assertOk();
        $this->assertNull($venue->fresh()->stage('Concert'));
    }

    public function test_a_venue_in_the_list_and_opened(): void
    {
        $venue = $this->venue();
        $venue->update(['address' => '5 Park Road', 'city' => 'Kolkata']);
        $this->actingAs($this->admin);

        $row = $this->getJson('/events/manage/venues/data')->assertOk()->json('response_schema.data.0');
        $this->assertSame(['In use', 'active', '5 Park Road, Kolkata', '4 zones'], [$row['status_label'], $row['status_tone'], $row['place_label'], $row['zones_count_label']]);
        // Set up one way at a time: the bigger of 92 (concert) and 64 (dinner), not both together.
        $this->assertSame('Up to 92 people', $row['capacity_label']);
        $this->assertArrayNotHasKey('arrangements_list', $row);

        $record = $this->getJson("/events/manage/venues/data/{$venue->uid}")->assertOk()->json('response_schema.data');
        $this->assertSame(['4', '2'], [$record['zones_total'], $record['arrangements_label']]);
        $this->assertSame([['Concert', '92 people'], ['Dinner', '64 people']], array_map(fn ($a) => [$a['title'], $a['holds']], $record['arrangements_list']));
        $stand = $record['arrangements_list'][0]['zones'][0];
        $this->assertSame(['Left stand', 'chair', '32'], [$stand['name'], $stand['icon'], $stand['size_label']]);
        $this->assertStringContainsString('Silver', $stand['note']);
        // Every detail of its seats that is filled in.
        $seats = collect($stand['seats'])->pluck('value', 'label');
        $this->assertSame(['A-D: 8', '25°'], [$seats['Rows and seats'], $seats['Turned by']]);
        $this->assertStringContainsString('A: 2', $seats['Rows that start further in']);
        $this->assertSame('Straight', collect($record['arrangements_list'][0]['zones'][1]['seats'])->pluck('value', 'label')['Shape of the rows']);

        // The list and the form name their components; the seat plan is in the opened venue.
        $this->assertSame('venue.summary', EventTables::venues()['row_component']);
        $this->assertSame('venue.details', EventForms::venue()['modes']['view']['component']);
    }
}
