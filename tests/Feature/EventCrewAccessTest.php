<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Services\AgendaRun;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\AgendaLinkRules;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\Fixtures\User;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Enums\Module as FoundationModule;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Uid;

/** What crew may open and do: only their duties, only at their event, only until it is over. */
class EventCrewAccessTest extends TestCase
{
    use WithCrew;

    private Event $event;

    private EventAgendaSession $talk;

    private EventFeedbackResponse $comment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        $this->event = $this->fullEvent();
        $day = $this->event->days()->first();
        $this->talk = EventAgendaSession::create(['event_id' => $this->event->id, 'day_id' => $day->id, 'title' => 'Keynote', 'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHour(), 'status' => 'planned']);
        $this->comment = EventFeedbackResponse::create(['event_id' => $this->event->id, 'user_id' => $this->makeUser()->id, 'wall' => true, 'wall_status' => EventScreens::WAITING]);
    }

    private function fullEvent(array $attributes = []): Event
    {
        $event = $this->makeEvent($this->club, $attributes + ['title' => 'Annual Meet', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHours(5), 'meal_mode' => 'included', 'features' => ['schedule', 'screens'], 'feedback_enabled' => true]);
        app(EventSchedule::class)->syncDays($event);

        return $event;
    }

    /** What each duty opens. */
    private function pages(Event $event): array
    {
        return [
            EventCrew::ATTENDEES => ["/events/crew/{$event->uid}/attendees", "/events/crew/{$event->uid}/attendees/data"],
            EventCrew::CHECK_IN => ["/events/manage/{$event->uid}/check-in"],
            EventCrew::FOOD => ["/events/crew/{$event->uid}/food", "/events/crew/{$event->uid}/food/data"],
            EventCrew::AGENDA => ["/events/manage/{$event->uid}/agenda", "/events/manage/{$event->uid}/agenda/data", "/events/manage/schedule/rooms/{$event->uid}"],
            EventCrew::SCREEN => ["/events/manage/{$event->uid}/screen", "/events/manage/{$event->uid}/screen/wall"],
        ];
    }

    /** Everything each duty saves: [method, address, data]. */
    private function saves(string $duty): array
    {
        $pass = $this->registered($this->event, [], ['veg' => 1]);

        return match ($duty) {
            EventCrew::CHECK_IN => ['PUT', self::FOUNDATION.'/business-entity/update/event-check-in/'.$pass->uid, ['person' => 0, 'at' => 'day:'.$this->event->days()->first()->uid]],
            EventCrew::FOOD => ['POST', self::FOUNDATION.'/entity/store/event_meal_servings?event='.$this->event->uid, ['code' => $pass->uid]],
            EventCrew::AGENDA => ['PUT', self::FOUNDATION.'/business-entity/update/event-agenda/'.$this->event->uid, ['action' => 'start', 'session' => $this->talk->uid, 'token' => AgendaRun::token(app(EventSchedule::class)->agenda($this->event))]],
            EventCrew::SCREEN => ['PUT', "/events/manage/screen/posts/{$this->comment->uid}", ['wall_status' => EventScreens::SHOWN]],
            default => [],
        };
    }

    public function test_each_duty_opens_its_own_pages_and_no_other(): void
    {
        // As on a site for hosts only (host.shoz.in): crew administer no organisation.
        ConfProvider::from(FoundationModule::FOUNDATION)->host_admins_only = true;
        foreach (array_keys(EventCrew::DUTIES) as $duty) {
            $user = $this->crew($this->event, [$duty]);
            foreach (array_keys(EventCrew::DUTIES) as $other) {
                $this->actingAs($user);
                foreach ($this->pages($this->event)[$other] as $url) {
                    $this->assertSame($duty === $other ? 200 : 404, $this->get($url)->getStatusCode(), "{$duty}: {$url}");
                }
                if ($duty !== $other && ($save = $this->saves($other))) {
                    $this->actingAs($user);
                    $this->json(...$save)->assertNotFound();
                }
            }
            if ($save = $this->saves($duty)) {
                $this->actingAs($user);
                $answer = $this->json(...$save);
                $this->assertTrue($answer->isSuccessful(), "{$duty} saves: ".$answer->getContent());
            }
        }
        $this->assertSame([EventAgendaSession::STATUS_LIVE, EventScreens::SHOWN], [$this->talk->fresh()->status, $this->comment->fresh()->wall_status]);

        // Their dashboard too, but no page of the admins; and nothing for someone not in the crew.
        $this->actingAs($this->crew($this->event, array_keys(EventCrew::DUTIES)));
        $this->get("/events/crew/{$this->event->uid}")->assertOk();
        foreach (['/events/manage', "/events/manage/crew/data?event={$this->event->uid}", "/events/manage/{$this->event->uid}/links"] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->actingAs($this->makeUser('user'))->get("/events/crew/{$this->event->uid}")->assertForbidden();
    }

    public function test_every_page_of_the_admins_is_closed_to_crew(): void
    {
        $this->actingAs($this->crew($this->event, array_keys(EventCrew::DUTIES)));
        $pass = $this->registered($this->event);
        $e = $this->event->uid;
        foreach (['', '/data', "/data/{$e}", "/{$e}/links", "/{$e}/edit", "/{$e}/attendees", "/{$e}/attendees/data", "/{$e}/attendees/data/{$pass->uid}", "/{$e}/attendees.csv", "/registrations/{$pass->uid}", "/registrations/{$pass->uid}/summary",
            "/{$e}/codes", "/{$e}/schedule", "/{$e}/schedule/rooms", "/{$e}/schedule/sessions", "/sessions/{$this->talk->uid}", "/{$e}/crew", "/{$e}/crew/data", "/{$e}/feedback", '/venues', "/{$e}/seats"] as $page) {
            $this->assertContains($this->get('/events/manage'.$page)->getStatusCode(), [403, 404], $page);
        }
        $this->assertContains($this->postJson("/events/manage/registrations/{$pass->uid}/cancel")->getStatusCode(), [403, 404]);
        $this->assertContains($this->putJson("/events/manage/{$e}", ['title' => 'Mine'])->getStatusCode(), [403, 404]);
        // Days and sessions, and the setting there.
        $this->deleteJson(self::FOUNDATION.'/business-entity/delete/event-agenda-session/'.$this->talk->uid)->assertNotFound();
        $this->putJson(self::FOUNDATION.'/entity/update/events/'.$e, ['ask_days' => true])->assertNotFound();
    }

    public function test_crew_never_make_a_new_link_or_address(): void
    {
        $url = app(EventScreens::class)->url($this->event);
        $key = $this->event->fresh()->screen_key;
        AgendaLinkRules::url($this->event);
        $agendaKey = $this->event->fresh()->agenda_key;

        $this->actingAs($this->crew($this->event, [EventCrew::AGENDA, EventCrew::SCREEN]));
        $this->putJson("/events/manage/{$this->event->uid}/screen", ['message' => 'Welcome!', 'new_key' => true])->assertOk()->assertJsonPath('redirect_url', null);
        $this->putJson(self::FOUNDATION.'/entity/update/events/'.$this->event->uid, ['new_agenda_link' => true])->assertNotFound();
        $this->assertSame([$key, $agendaKey, 'Welcome!'], [$this->event->fresh()->screen_key, $this->event->fresh()->agenda_key, $this->event->fresh()->screen_message]);
        $this->get("/events/manage/{$this->event->uid}/agenda")->assertOk()->assertDontSee('New link')->assertDontSee('Days and sessions')->assertSee('Agenda screen');
        $this->get("/events/manage/{$this->event->uid}/screen")->assertOk()->assertSee($url, false)->assertDontSee(route('events.manage.edit', $this->event->uid), false);

        // The admin still does both.
        $this->actingAs($this->admin);
        $this->get("/events/manage/{$this->event->uid}/agenda")->assertOk()->assertSee('New link')->assertSee('Days and sessions');
        $this->putJson("/events/manage/{$this->event->uid}/screen", ['new_key' => true])->assertOk();
        $this->assertNotSame($key, $this->event->fresh()->screen_key);
    }

    public function test_crew_of_two_events_have_the_duties_of_each(): void
    {
        $second = $this->fullEvent(['title' => 'Second']);
        $user = $this->crew($this->event, [EventCrew::CHECK_IN]);
        $this->crew($second, [EventCrew::FOOD], $user);
        $this->actingAs($user);

        $this->get("/events/crew/{$this->event->uid}")->assertOk()->assertSee('Annual Meet')->assertSee('0 of 0 checked in')->assertDontSee('given');
        $this->get("/events/crew/{$second->uid}")->assertOk()->assertSee('Second')->assertSee('Veg 0 of 0 given')->assertDontSee('checked in');
        $this->get("/events/manage/{$second->uid}/check-in")->assertNotFound();
        $this->get("/events/crew/{$this->event->uid}/food")->assertNotFound();
        $this->get('/events/crew/'.$this->fullEvent()->uid.'/attendees')->assertNotFound();
    }

    public function test_the_dashboard_shows_each_duty_with_its_numbers_to_the_crew_and_the_admin(): void
    {
        $this->registered($this->event, ['guests' => 2], ['veg' => 2, 'non_veg' => 1]);
        $day = $this->event->days()->first();
        $this->actingAs($this->admin);
        $this->checkIn($this->registered($this->event, ['name' => 'Bina']), 0, ['at' => 'day:'.$day->uid])->assertOk();

        foreach ([$this->crew($this->event, array_keys(EventCrew::DUTIES)), $this->admin] as $user) {
            $this->actingAs($user)->get("/events/crew/{$this->event->uid}")->assertOk()
                ->assertSee('4 people')->assertSee('1 of 4 checked in')->assertSee('Veg 0 of 2 given, Non-veg 0 of 1 given')->assertSee('Now: Keynote')->assertSee('1 comment waiting');
        }
        // A feature switched off later: its card and its page are gone.
        $this->event->update(['feature_screens' => false, 'meal_mode' => 'off']);
        $crew = EventCrewMember::query()->first()->user_id;
        $this->actingAs(User::find($crew));
        $this->get("/events/crew/{$this->event->uid}")->assertOk()->assertDontSee('waiting')->assertDontSee('given');
        $this->get("/events/crew/{$this->event->uid}/food")->assertNotFound();
        $this->get("/events/manage/{$this->event->uid}/screen")->assertNotFound();
    }

    public function test_crew_land_on_their_dashboard_and_get_in_where_the_site_is_for_hosts_only(): void
    {
        ConfProvider::from(FoundationModule::FOUNDATION)->host_admins_only = true;
        Route::middleware(['web', 'auth'])->get('/dashboard', fn () => 'the site\'s own')->name('dashboard');
        Route::getRoutes()->refreshNameLookups();
        $lands = fn ($user) => $this->actingAs($user)->get('/dashboard');

        $crew = $this->crew($this->event, [EventCrew::FOOD]);
        $lands($crew)->assertRedirect(route('events.crew.show', $this->event->uid));
        // Their own pages of the site, like any member's; the admins' pages stay closed.
        $this->get('/events')->assertOk();
        $this->get("/events/manage/{$this->event->uid}/attendees")->assertForbidden();

        // Of several events: the one that is on, then the next one, and a cancelled one last.
        $next = $this->fullEvent(['starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHours(5)]);
        $this->crew($next, [EventCrew::FOOD], $crew);
        $lands($crew)->assertRedirect(route('events.crew.show', $this->event->uid));
        $this->event->update(['status' => Event::STATUS_CANCELLED]);
        $lands($crew)->assertRedirect(route('events.crew.show', $next->uid));

        // Its time is over, or they are removed: out, like everyone who is no host.
        $this->travelTo($next->ends_at->copy()->addHours(25));
        $lands($crew)->assertRedirect(route('host.start'));
        $this->get('/events')->assertRedirect(route('host.start'));
        $this->travelBack();
        EventCrewMember::query()->where('user_id', $crew->id)->delete();
        $lands($crew)->assertRedirect(route('host.start'));

        // The admin, also one who is crew somewhere, keeps the site's own dashboard.
        $this->crew($next, [EventCrew::FOOD], $this->admin);
        $lands($this->admin)->assertOk()->assertSee('own');
        $lands($this->makeUser('user'))->assertRedirect(route('host.start'));
    }

    public function test_the_link_alone_opens_nothing(): void
    {
        // The app has its own sign-in page; here only that one is needed first.
        $this->getJson("/events/crew/{$this->event->uid}")->assertUnauthorized();
        foreach ([$this->makeUser('user'), $this->memberOf($this->club), $this->memberOf($this->makeOrganisation('Others'), 'admin')] as $user) {
            $this->actingAs($user)->get("/events/crew/{$this->event->uid}")->assertForbidden()
                ->assertSee('Sign in with the email or mobile number your invitation went to.')->assertDontSee('Annual Meet');
        }
        $this->get('/events/crew/'.Uid::make())->assertNotFound();
    }

    public function test_someone_removed_is_out_at_once_and_so_is_everyone_when_the_organisation_is_switched_off(): void
    {
        $user = $this->crew($this->event, [EventCrew::CHECK_IN]);
        $this->actingAs($user);
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertOk();
        $this->club->update(['status' => 'inactive']);
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertNotFound();
        $this->club->update(['status' => 'active']);
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertOk();
        EventCrewMember::query()->where('user_id', $user->id)->delete();
        $this->get("/events/manage/{$this->event->uid}/check-in")->assertNotFound();
    }

    public function test_the_crews_time_ends_some_hours_after_the_event(): void
    {
        $user = $this->crew($this->event, [EventCrew::CHECK_IN]);
        $open = function () use ($user) {
            $this->actingAs($user);

            return [$this->get("/events/manage/{$this->event->uid}/check-in")->getStatusCode(), str_contains($this->get("/events/crew/{$this->event->uid}")->assertOk()->getContent(), 'This event is over.')];
        };
        $this->event->update(['starts_at' => now()->subHours(30), 'ends_at' => now()->subHours(23)]);
        $this->assertSame([200, false], $open());
        $this->event->update(['ends_at' => now()->subHours(25)]);
        $this->assertSame([404, true], $open());
        ConfProvider::from(Module::EVENT)->crew_access_hours_after = 48;
        $this->assertSame([200, false], $open());
        ConfProvider::from(Module::EVENT)->crew_access_hours_after = 0;
        // No end time: the end of the day it starts.
        $this->event->update(['starts_at' => now()->startOfDay(), 'ends_at' => null]);
        $this->assertSame([200, false], $open());
        $this->event->update(['starts_at' => now()->subDay()]);
        $this->assertSame([404, true], $open());
        // Never for the admin.
        $this->actingAs($this->admin)->get("/events/manage/{$this->event->uid}/check-in")->assertOk();
    }

    public function test_the_small_list_has_nothing_to_contact_anyone_no_amount_and_no_pass(): void
    {
        $asha = $this->registered($this->event, ['guests' => 1, 'email' => 'asha@example.test', 'phone' => '+919812345678', 'note' => 'Window seat', 'donation' => 750], ['veg' => 2]);
        $asha->savePeople([['name' => 'Asha Rao', 'email' => 'asha@example.test', 'phone' => '+919812345678', 'role' => 'registrant', 'ticket' => 'Pass'], ['name' => 'Bina Rao', 'phone' => '+919812345679', 'role' => 'guest', 'ticket' => 'Pass']]);
        $noName = $this->makeUser();
        $this->event->registrations()->create(['user_id' => $noName->id, 'status' => 'cancelled']);
        $this->actingAs($this->crew($this->event, [EventCrew::ATTENDEES]));

        $answer = $this->getJson("/events/crew/{$this->event->uid}/attendees/data")->assertOk()->assertJsonPath('response_schema.meta.pagination.total', 2);
        $this->assertSame(['name' => 'Asha Rao', 'people_label' => '2 people', 'status_label' => 'Confirmed', 'checked_in_label' => 'No', 'tickets_label' => 'Pass × 2', 'seats_label' => '', 'meals_label' => '2 Veg', 'days_label' => ''],
            array_diff_key($answer->json('response_schema.data.0'), ['uid' => 1]));
        foreach (['asha@example.test', '98123', 'Window', '750', $asha->uid, $asha->fresh()->short_code, $noName->email] as $hidden) {
            $this->assertStringNotContainsString($hidden, $answer->getContent());
        }

        // Searched by name only, also the account's where none was typed.
        $found = fn (string $search) => $this->getJson("/events/crew/{$this->event->uid}/attendees/data?search=".urlencode($search))->json('response_schema.meta.pagination.total');
        $this->assertSame([1, 1, 0, 0, 0], [$found('asha r'), $found($noName->name), $found('asha@example'), $found('98123'), $found('%')]);
    }
}
