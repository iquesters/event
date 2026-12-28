<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Support\EventFeatures;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Tests\TestCase;

/** Event setup in steps, and the feature packs an event uses (round 1: Core only; packs coming). */
class EventSetupStepsTest extends TestCase
{
    public function test_event_setup_is_in_steps_ending_in_review_and_publish(): void
    {
        $schema = EventForms::details();
        $this->assertSame('steps', $schema['layout']);
        // One node per part down the left.
        $this->assertSame('side', $schema['stepsNav']);

        $sections = array_values(array_filter($schema['fields'], fn ($f) => ($f['type'] ?? null) === 'section'));
        $steps = array_values(array_unique(array_map(fn ($f) => $f['step'] ?? $f['id'], $sections)));
        // No Features step while no pack is built: there would be nothing to choose. Seating: the
        // saved venue and how it is set up are chosen in When and where (in person), not a step.
        $packs = EventFeatures::available() === [] ? [] : ['features'];
        if (in_array(EventFeatures::VENUE, EventFeatures::available(), true)) {
            $ids = array_column($schema['fields'], 'id');
            $this->assertNull(collect($sections)->firstWhere('id', 'seating'));
            $this->assertGreaterThan(array_search('when', $ids, true), array_search('venue_id', $ids, true));
            $this->assertLessThan(array_search('venue', $ids, true), array_search('venue_id', $ids, true));
            $this->assertSame(['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], collect($schema['fields'])->firstWhere('id', 'venue_id')['showWhen']);
        }
        // The Agenda step comes with its pack, only when that is ticked.
        if (in_array(EventFeatures::SCHEDULE, EventFeatures::available(), true)) {
            $packs[] = 'agenda';
            $this->assertContains(['field' => 'features', 'equals' => EventFeatures::SCHEDULE], collect($sections)->firstWhere('step', 'agenda')['showWhen']);
        }
        $this->assertSame(['basics', 'when', 'look', ...$packs, 'registration', 'tickets', 'feedback', 'publish'], $steps);

        // The steps people may pass by say so.
        $optional = collect($sections)->filter(fn ($f) => ($f['optional'] ?? false) === true)->pluck('step')->unique()->values()->all();
        $this->assertSame(['look', ...$packs, 'feedback'], $optional);

        // Review and publish: the summary, then who sees it and its status (a new event starts as a draft).
        $publish = collect($sections)->firstWhere('id', 'publish');
        $this->assertTrue($publish['review']);
        $ids = array_column($schema['fields'], 'id');
        $this->assertGreaterThan(array_search('publish', $ids, true), array_search('status', $ids, true));
        $this->assertGreaterThan(array_search('publish', $ids, true), array_search('visibility', $ids, true));
        $this->assertSame('draft', collect($schema['fields'])->firstWhere('id', 'status')['default']);
        // …with registration open: unticked, it could be published with nobody able to register.
        $this->assertTrue(collect($schema['fields'])->firstWhere('id', 'registration_open')['default']);
    }

    public function test_packs_not_built_yet_cannot_be_switched_on(): void
    {
        // Built so far: Agenda, Venue and seating, Screens. The rest say "coming soon".
        $this->assertSame([EventFeatures::SCHEDULE, EventFeatures::VENUE, EventFeatures::SCREENS], EventFeatures::available());
        foreach (EventFeatures::options() as $option) {
            $built = in_array($option['value'], EventFeatures::available(), true);
            $this->assertSame(! $built, (bool) ($option['disabled'] ?? false), $option['value']);
            $built ? $this->assertStringNotContainsString('coming soon', $option['label']) : $this->assertStringContainsString('coming soon', $option['label']);
        }

        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $this->postJson('/events/manage', [
            'organisation_id' => $organisation->id,
            'title' => 'Alumni Meet',
            'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'),
            'venue' => 'School hall',
            'visibility' => 'members',
            'status' => 'draft',
            'features' => ['sponsors', 'not-a-pack'],
        ])->assertCreated();

        $event = Event::query()->latest('id')->firstOrFail();
        $this->assertSame([], EventFeatures::of($event));
        $this->assertFalse($event->feature_sponsors);
        $this->assertTrue(EventFeatures::on($event, EventFeatures::CORE));
        $this->assertFalse(EventFeatures::on($event, EventFeatures::SPONSORS));
        $this->getJson('/events/manage/data/'.$event->uid)->assertOk()->assertJsonPath('response_schema.data.features', []);
    }

    public function test_events_made_before_packs_keep_core_only_and_nothing_saved_is_lost(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));

        // Made before packs: no list at all.
        $old = $this->makeEvent($organisation);
        $this->assertSame([], EventFeatures::of($old));
        $this->assertTrue(EventFeatures::on($old, EventFeatures::CORE));

        // A pack saved earlier stays when the event is saved without it (it isn't offered yet).
        $old->forceFill(EventFeatures::columns([EventFeatures::SPONSORS]))->save();
        $this->putJson('/events/manage/'.$old->uid, [
            'organisation_id' => $organisation->id,
            'title' => $old->title,
            'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'),
            'venue' => 'School hall',
            'visibility' => 'members',
            'status' => 'draft',
        ])->assertOk();
        $this->assertSame([EventFeatures::SPONSORS], EventFeatures::of($old->fresh()));
        // …but it does nothing until the pack is built.
        $this->assertFalse(EventFeatures::on($old->fresh(), EventFeatures::SPONSORS));
    }
}
