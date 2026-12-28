<?php

namespace Iquesters\Event\Tests\Feature;

use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\AgendaLinkRules;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Organisation\Models\Organisation;
use Laravel\Sanctum\Sanctum;

/** The agenda screen for the hall, the Run the agenda page, and the small agenda on the event page. */
class AgendaScreenTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EventSeeder::class);
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    /** On now: a talk on now, tea and a workshop with seats after it, a panel in the evening. */
    private function fair(array $extra = []): Event
    {
        $this->travelTo(now()->setTime(12, 0));
        $event = $this->makeEvent($this->club, $extra + [
            'title' => 'Book Fair', 'description' => 'A day for readers.', 'visibility' => 'public', 'features' => ['schedule'],
            'starts_at' => now()->setTime(9, 0), 'ends_at' => now()->setTime(20, 0), 'times_utc' => true,
        ]);
        app(EventSchedule::class)->syncDays($event);
        $hall = $event->rooms()->create(['name' => 'Main hall', 'sort' => 1]);
        $day = $event->days()->first();
        foreach ([['Welcome', 9, 10], ['Talk', 11, 13], ['Tea', 13, 14], ['Workshop', 15, 16], ['Panel', 17, 18]] as [$title, $from, $to]) {
            $event->agendaSessions()->create([
                'day_id' => $day->id, 'room_id' => $hall->id, 'title' => $title, 'speakers' => $title === 'Talk' ? 'Asha Rao' : null,
                'starts_at' => now()->setTime($from, 0), 'ends_at' => now()->setTime($to, 0), 'status' => EventAgendaSession::STATUS_PLANNED,
                'capacity' => $title === 'Workshop' ? 25 : null, 'online_url' => $title === 'Workshop' ? 'https://example.test/private-link' : null,
            ]);
        }

        return $event->fresh();
    }

    private function path(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    public function test_the_screen_needs_no_sign_in_and_shows_only_the_agenda(): void
    {
        $event = $this->fair();
        $url = $this->path(AgendaLinkRules::url($event));
        $this->assertSame($url, $this->path(AgendaLinkRules::url($event->fresh())));

        $page = $this->get($url)->assertOk()->assertSee('Book Fair')->assertSee('noindex');
        $answer = $this->getJson($url.'/data')->assertOk();
        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $data = $answer->json('data');
        $this->assertSame('Talk', $data['rooms'][0]['now']['title']);
        $this->assertSame('Tea', $data['rooms'][0]['next']['title']);
        $this->assertSame(['ended', 'live', 'planned', 'planned', 'planned'], array_column($data['sessions'], 'status'));
        foreach ([$page->getContent(), $answer->getContent()] as $shown) {
            $this->assertStringNotContainsString('private-link', $shown);
            $this->assertStringNotContainsString('capacity', $shown);
            $this->assertStringNotContainsString('reserved', $shown);
        }
    }

    public function test_a_new_link_stops_the_old_one(): void
    {
        $event = $this->fair();
        $old = $this->path(AgendaLinkRules::url($event));
        $save = "/api/foundation/v1/entity/update/events/{$event->uid}";

        // Not by another organisation's admin; and nothing else of the event is saved this way.
        Sanctum::actingAs($this->memberOf($this->makeOrganisation('Beta Club'), 'admin'));
        $this->putJson($save, ['new_agenda_link' => '1'])->assertNotFound();
        Sanctum::actingAs($this->admin);
        $this->putJson($save, ['title' => 'Mine'])->assertNotFound();
        $new = $this->path($this->putJson($save, ['new_agenda_link' => '1', 'agenda_key' => str_repeat('a', 32), 'title' => 'Mine'])->assertOk()->json('response_schema.data.url'));

        $this->assertNotSame($old, $new);
        $this->assertSame('Book Fair', $event->fresh()->title);
        $this->assertNotSame(str_repeat('a', 32), $event->fresh()->agenda_key);
        $this->get($old)->assertNotFound();
        $this->getJson($old.'/data')->assertNotFound();
        $this->get($new)->assertOk();
    }

    public function test_a_draft_event_and_one_without_agenda_look_missing(): void
    {
        $event = $this->fair();
        $url = $this->path(AgendaLinkRules::url($event));
        $event->update(['status' => Event::STATUS_DRAFT]);
        $this->get($url)->assertNotFound();
        $this->getJson($url.'/data')->assertNotFound();
        $this->actingAs($this->admin)->get("/events/manage/{$event->uid}/links")->assertOk()->assertSee('Run the agenda')->assertDontSee('Agenda screen');

        $event->update(['status' => Event::STATUS_PUBLISHED, 'feature_schedule' => false]);
        $this->get($url)->assertNotFound();
        $this->get('/agenda/'.str_repeat('a', 32))->assertNotFound();
        $this->get("/events/manage/{$event->uid}/links")->assertOk()->assertDontSee('Run the agenda');
        $this->get("/events/manage/{$event->uid}/agenda")->assertNotFound();
    }

    public function test_the_run_page_is_for_the_events_organisers(): void
    {
        $event = $this->fair();
        $links = $this->actingAs($this->admin)->get("/events/manage/{$event->uid}/links")->assertOk()->assertSee('Run the agenda')->assertSee('Agenda screen')->getContent();
        $this->assertSame(substr_count($links, '<a '), substr_count($links, 'target="_blank"'));

        $this->get("/events/manage/{$event->uid}/schedule")->assertOk()->assertSee('Run the agenda')->assertSee('Agenda screen');
        $this->get("/events/manage/{$event->uid}/agenda")->assertOk()->assertSee('Run the agenda')->assertSee('Main hall')->assertSee('New link');
        $room = $this->getJson("/events/manage/{$event->uid}/agenda/data")->assertOk()->json('response_schema.data.rooms.0');
        $this->assertSame(['Welcome', 'Talk', 'Tea', 'Workshop', 'Panel'], array_column($room['sessions'], 'title'));
        $this->assertNotEmpty($room['token']);
        $this->getJson("/events/manage/{$event->uid}/agenda/data?day={$event->days()->sole()->uid}")->assertOk();
        $this->getJson("/events/manage/{$event->uid}/agenda/data?day=nothing")->assertNotFound();

        // Another organisation's admin, and a member.
        foreach ([$this->memberOf($this->makeOrganisation('Beta Club'), 'admin'), $this->memberOf($this->club)] as $other) {
            auth()->forgetGuards();
            $this->assertContains($this->actingAs($other)->get("/events/manage/{$event->uid}/agenda")->status(), [403, 404]);
            $this->assertContains($this->getJson("/events/manage/{$event->uid}/agenda/data")->status(), [403, 404]);
        }
    }

    public function test_the_event_page_shows_a_small_agenda_before_the_description(): void
    {
        $event = $this->fair();
        // On now or next: not the one that is over.
        $page = $this->get("/e/{$event->uid}")->assertOk()->assertSee('View more')->assertDontSee('Schedule')->getContent();
        $small = substr($page, strpos($page, 'data-agenda-small'), strpos($page, 'data-agenda-all') - strpos($page, 'data-agenda-small'));
        foreach (['Talk', 'Tea', 'Workshop', 'Main hall', 'Now'] as $shown) {
            $this->assertStringContainsString($shown, $small);
        }
        $this->assertStringNotContainsString('Welcome', $small);
        $this->assertStringNotContainsString('Panel', $small);
        $this->assertLessThan(strrpos($page, 'A day for readers.'), strpos($page, 'data-agenda-small'));
        $this->assertSame(1, substr_count($page, 'id="schedule"'));

        // Members' page: the same.
        $this->actingAs($this->memberOf($this->club))->get("/events/{$event->uid}")->assertOk()
            ->assertSeeInOrder(['data-agenda-small', 'View more', 'data-agenda-all', 'A day for readers.'], false);

        // Cancelled, and a time changed during the event.
        $event->agendaSessions()->where('title', 'Tea')->firstOrFail()->update(['status' => EventAgendaSession::STATUS_CANCELLED]);
        $workshop = $event->agendaSessions()->where('title', 'Workshop')->firstOrFail();
        $workshop->setMeta(EventAgendaSession::META_PLANNED_STARTS_AT, now()->setTime(14, 30)->toDateTimeString());
        auth()->forgetGuards();
        $this->get("/e/{$event->uid}")->assertOk()->assertSee('Cancelled')->assertSee('(was ');

        // Three or fewer: all of it, without a button.
        $event->agendaSessions()->whereIn('title', ['Welcome', 'Panel'])->get()->each->delete();
        $this->get("/e/{$event->uid}")->assertOk()->assertDontSee('View more')->assertSee('Workshop');
    }

    public function test_the_small_agenda_shows_the_date_of_a_session_that_is_not_on_the_first_day(): void
    {
        $event = $this->fair(['ends_at' => now()->addDay()->setTime(20, 0)]);
        $second = $event->days()->get()[1];
        $event->agendaSessions()->get()->each(fn (EventAgendaSession $session) => $session->update([
            'day_id' => $second->id, 'starts_at' => $session->starts_at->addDay(), 'ends_at' => $session->ends_at->addDay(),
        ]));

        // All three are on the second day: each with its date.
        $page = $this->get("/e/{$event->uid}")->assertOk()->getContent();
        $small = substr($page, strpos($page, 'data-agenda-small'), strpos($page, 'data-agenda-all') - strpos($page, 'data-agenda-small'));
        $this->assertSame(3, substr_count($small, LocalTime::show($event->agendaSessions()->first()->starts_at, 'day').', '));
    }
}
