<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event as Events;
use Iquesters\Commerce\Services\OrderService;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Services\EventCodes;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Support\EventActivity;
use Iquesters\Event\Support\PageWarnings;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Models\ActivityMeta;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;

/** Who registered, who was let in, who changed the event (Support\EventActivity). */
class EventActivityTest extends TestCase
{
    private Organisation $club;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->club = $this->makeOrganisation('Alpha Club');
        $this->admin = $this->memberOf($this->club, 'admin');
    }

    /** @return Collection<int, Activity> */
    private function entries(string $what): Collection
    {
        return Activity::query()->with('metas')->where('action', "event.{$what}")->orderBy('id')->get();
    }

    private function details(Activity $activity): array
    {
        return $activity->metas->pluck('meta_value', 'meta_key')->all();
    }

    /** The only entry of an action, checked: who (nobody: the system) and the organisation. */
    private function entry(string $what, ?int $userId): array
    {
        $activity = $this->entries($what)->sole();
        $this->assertSame([$userId, $userId === null, (int) $this->club->id], [$activity->user_id === null ? null : (int) $activity->user_id, $activity->role === 'system', (int) $activity->organisation_id], $what);

        return $this->details($activity) + ['record' => $activity->record_uid];
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'organisation_id' => $this->club->id, 'title' => 'Talk', 'status' => 'published', 'visibility' => 'public',
            'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'venue' => 'Library', 'registration_open' => true, 'is_paid' => true,
            'tickets' => [['name' => 'Entry', 'price' => 300, 'for' => 'everyone']],
        ];
    }

    private function paidEvent(array $extra = []): Event
    {
        $this->actingAs($this->admin)->postJson('/events/manage', $this->form($extra))->assertCreated();

        return Event::query()->latest('id')->first();
    }

    private function people(int $guests, array $extra = []): array
    {
        return $extra + ['name' => 'Rahul Sen', 'phone' => '9800000001', 'email' => 'rahul@example.test', 'gender' => 'male', 'meal' => 'veg', 'note' => 'Wheelchair please', 'accept_terms' => true,
            'guests' => array_map(fn ($i) => ['name' => 'Bina Sen', 'relation' => 'spouse', 'gender' => 'female', 'age_group' => 'adult', 'meal' => 'veg', 'phone' => '9800000002', 'email' => 'bina@example.test'], $guests ? range(1, $guests) : [])];
    }

    /** Nothing about a person is in any entry. */
    private function assertNothingPersonal(string ...$more): void
    {
        $all = ActivityMeta::query()->pluck('meta_value')->implode("\n");
        foreach (['Rahul', 'Bina', 'Sen', 'example.test', '98000', 'Wheelchair', 'female', ...$more] as $personal) {
            $this->assertStringNotContainsString($personal, $all);
        }
    }

    public function test_a_free_registration_and_its_cancelling_by_the_person_and_by_an_organiser(): void
    {
        $event = $this->makeEvent($this->club);
        $rahul = $this->memberOf($this->club);
        $this->actingAs($rahul)->postJson("/events/{$event->uid}/register", ['guests' => 2, 'note' => 'Wheelchair please'])->assertOk();
        $registration = EventRegistration::query()->sole();
        $details = $this->entry('registered', $rahul->id);
        $this->assertSame([$registration->uid, $event->uid, '3', 'registered'], [$details['record'], $details['event'], $details['people'], $details['status']]);

        $this->deleteJson("/events/{$event->uid}/register")->assertOk();
        $this->assertSame(EventActivity::BY_PERSON, $this->entry('registration_cancelled', $rahul->id)['cancelled_by']);

        // Again, and an organiser cancels it: once, also when they click twice.
        $this->postJson("/events/{$event->uid}/register", ['guests' => 0])->assertOk();
        $this->actingAs($this->admin)->postJson("/events/manage/registrations/{$registration->uid}/cancel")->assertOk();
        $this->postJson("/events/manage/registrations/{$registration->uid}/cancel")->assertOk();
        $entries = $this->entries('registration_cancelled');
        $this->assertCount(2, $entries);
        $this->assertSame([(int) $this->admin->id, EventActivity::BY_ORGANISER], [(int) $entries[1]->user_id, $this->details($entries[1])['cancelled_by']]);
        $this->assertNothingPersonal();
    }

    public function test_a_paid_registration_changed_corrected_and_cancelled(): void
    {
        $event = $this->paidEvent();
        $rahul = $this->makeUser();
        $api = '/api/event/v1/me/events/'.$event->uid;
        $this->actingAs($rahul, 'sanctum')->postJson("{$api}/register", $this->people(1))->assertOk();
        $registration = EventRegistration::query()->sole();
        $details = $this->entry('registered', $rahul->id);
        $this->assertSame(['2', '600', 'awaiting_payment'], [$details['people'], $details['amount'], $details['status']]);

        // One guest fewer: how many, and the total, before and after.
        $this->postJson("{$api}/change", $this->people(0))->assertOk();
        $details = $this->entry('registration_changed', $rahul->id);
        $this->assertSame(['2', '1', '600', '300'], [$details['old.people'], $details['new.people'], $details['old.total'], $details['new.total']]);

        // An organiser corrects the name and mobile: only which details.
        $this->actingAs($this->admin)->putJson("/events/manage/registrations/{$registration->uid}", ['name' => 'Rahul K Sen', 'phone' => '9800000009', 'gender' => 'male', 'meal' => 'veg', 'guests' => []])->assertOk();
        $entry = $this->entries('registration_changed')->last();
        $this->assertSame([(int) $this->admin->id, 'name, mobile', EventActivity::BY_ORGANISER], [(int) $entry->user_id, $this->details($entry)['details_changed'], $this->details($entry)['changed_by']]);

        // Its order is cancelled too, which comes back to the registration: still one entry.
        $this->postJson("/events/manage/registrations/{$registration->uid}/cancel")->assertOk();
        $this->assertSame(EventActivity::BY_ORGANISER, $this->entry('registration_cancelled', $this->admin->id)['cancelled_by']);
        $this->assertNothingPersonal('Rahul K');
    }

    public function test_an_order_cancelled_in_commerce_cancels_the_registration_once(): void
    {
        $event = $this->paidEvent();
        $this->actingAs($this->makeUser(), 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(0))->assertOk();
        $this->actingAs($this->admin);
        app(OrderService::class)->cancel(EventRegistration::query()->sole()->order, 'Asked by phone', (int) $this->admin->id);
        $this->assertSame(EventRegistration::STATUS_CANCELLED, EventRegistration::query()->sole()->status);
        $this->assertSame(EventActivity::BY_ORDER, $this->entry('registration_cancelled', $this->admin->id)['cancelled_by']);
    }

    public function test_not_paid_in_time_is_the_system_even_when_someone_signed_in_opens_the_page(): void
    {
        ConfProvider::from(Module::EVENT)->update(['booking_minutes' => 25]);
        $event = $this->paidEvent(['limit_places' => true, 'capacity' => 5]);
        $this->actingAs($this->makeUser(), 'sanctum')->postJson('/api/event/v1/me/events/'.$event->uid.'/register', $this->people(0))->assertOk();

        $this->travel(26)->minutes();
        $this->actingAs($this->makeUser(), 'sanctum')->getJson('/api/event/v1/public/events/'.$event->uid)->assertOk();
        $this->assertSame(EventRegistration::STATUS_CANCELLED, EventRegistration::query()->sole()->status);
        $details = $this->entry('registration_cancelled', null);
        $this->assertSame(EventActivity::BY_TIME, $details['cancelled_by']);
        $this->assertArrayNotHasKey('ip', $details);
        $this->assertArrayNotHasKey('device', $details);
        $this->assertSame('0', (string) $this->entries('registration_cancelled')->sole()->created_by);
    }

    public function test_check_in_and_undo_at_the_entrance_and_on_a_day(): void
    {
        $this->seed(EventSeeder::class);
        $event = $this->makeEvent($this->club);
        $pass = $event->registrations()->create(['user_id' => $this->memberOf($this->club)->id, 'status' => 'registered', 'guests' => 2, 'name' => 'Rahul Sen']);
        $this->actingAs($this->admin);
        $url = "/events/manage/{$event->uid}/check-in";

        // A scan, undoing without a check-in, and the same person twice, are no entries.
        $this->postJson($url, ['code' => $pass->uid])->assertOk();
        $this->checkIn($pass, 0, ['undo' => true])->assertStatus(409);
        $this->checkIn($pass)->assertOk();
        $this->checkIn($pass)->assertStatus(409);
        $this->checkIn($pass, 0, ['undo' => true])->assertOk();
        $details = $this->entry('checked_in', $this->admin->id);
        $this->assertSame([$pass->uid, $event->uid, '1'], [$details['record'], $details['event'], $details['people']]);
        $this->assertSame($pass->uid, $this->entry('check_in_undone', $this->admin->id)['record']);

        // With days: each day by itself.
        $event->update(['feature_schedule' => true, 'ends_at' => $event->starts_at->copy()->addDay()]);
        app(EventSchedule::class)->syncDays($event);
        $day = $event->days()->first();
        $at = 'day:'.$day->uid;
        $this->checkIn($pass, 0, ['at' => $at, 'undo' => true])->assertStatus(409);
        $this->checkIn($pass, 0, ['at' => $at])->assertOk();
        $this->checkIn($pass, 0, ['at' => $at, 'undo' => true])->assertOk();
        $this->assertCount(2, $this->entries('checked_in'));
        $this->assertCount(2, $this->entries('check_in_undone'));
        $this->assertSame($day->uid, $this->details($this->entries('checked_in')->last())['day']);

        // Moved to other dates: a day whose only check-in was undone goes.
        $event->update(['starts_at' => $event->starts_at->copy()->addDays(5), 'ends_at' => $event->starts_at->copy()->addDays(6)]);
        app(EventSchedule::class)->syncDays($event);
        $this->assertNull($day->fresh());
        $this->assertNothingPersonal();
    }

    public function test_an_event_made_changed_cancelled_and_deleted(): void
    {
        $event = $this->paidEvent(['status' => 'draft']);
        $details = $this->entry('event_created', $this->admin->id);
        $this->assertSame(['Talk', 'draft', 'Entry: 300'], [$details['title'], $details['status'], $details['tickets']]);
        $ticket = $event->tickets()->sole()->product_id;
        $save = fn (array $extra) => $this->actingAs($this->admin)->putJson("/events/manage/{$event->uid}", $this->form($extra + [
            'status' => 'draft', 'tickets' => [['product_id' => $ticket, 'name' => 'Entry', 'price' => 350, 'for' => 'everyone']],
        ]))->assertOk();

        // One entry for one save, the price included; words that can be long only by their name.
        $save(['title' => 'Big talk', 'description' => 'Come and listen', 'limit_places' => true, 'capacity' => 50]);
        $details = $this->entry('event_changed', $this->admin->id);
        $this->assertSame(['Talk', 'Big talk', '50', 'Entry: 300', 'Entry: 350', 'description'],
            [$details['old.title'], $details['new.title'], $details['new.capacity'], $details['old.tickets'], $details['new.tickets'], $details['also_changed']]);
        $this->assertArrayNotHasKey('old.starts_at', $details);
        $this->assertStringNotContainsString('listen', implode(' ', $details));

        // Saved again as it is: nothing changed, no entry.
        $save(['title' => 'Big talk', 'description' => 'Come and listen', 'limit_places' => true, 'capacity' => 50]);
        $this->assertCount(1, $this->entries('event_changed'));

        $save(['title' => 'Big talk', 'description' => 'Come and listen', 'limit_places' => true, 'capacity' => 50, 'status' => 'published']);
        $details = $this->entry('event_published', $this->admin->id);
        $this->assertSame(['draft', 'published'], [$details['old.status'], $details['new.status']]);
        $save(['title' => 'Big talk', 'description' => 'Come and listen', 'limit_places' => true, 'capacity' => 50, 'status' => 'cancelled']);
        $this->entry('event_cancelled', $this->admin->id);

        $event->fresh()->delete();
        $this->assertSame($event->uid, $this->entry('event_deleted', $this->admin->id)['record']);
    }

    public function test_venues_rooms_sessions_and_codes(): void
    {
        // Days and sessions saves through foundation: the entities must be there.
        $this->seed(EventSeeder::class);
        $this->actingAs($this->admin)->postJson('/events/manage/venues', $venueForm = [
            'organisation_id' => $this->club->id, 'name' => 'Town Hall', 'city' => 'Kolkata', 'status' => 'active',
            'zones' => [['name' => 'Stalls', 'kind' => 'numbered', 'rows' => 'A-B: 4']],
        ])->assertCreated();
        $venue = \Iquesters\Event\Models\EventVenue::query()->with('zones')->sole();
        $zone = $venue->zones[0]->uid;
        $this->assertSame('1', $this->entry('venue_created', $this->admin->id)['zones']);
        $venueForm['zones'][0]['uid'] = $zone;
        $this->putJson("/events/manage/venues/{$venue->uid}", $venueForm)->assertOk();
        $this->assertCount(0, $this->entries('venue_changed'));
        $venueForm['zones'][0]['rows'] = 'A-C: 4';
        $this->putJson("/events/manage/venues/{$venue->uid}", ['name' => 'Town Hall 2'] + $venueForm)->assertOk();
        $details = $this->entry('venue_changed', $this->admin->id);
        $this->assertSame(['Town Hall', 'Town Hall 2', '1'], [$details['old.name'], $details['new.name'], $details['zones_changed']]);
        $this->postJson("/events/manage/venues/{$venue->uid}/seats", ['zone' => $zone, 'row' => 'A', 'number' => 1])->assertOk();
        $this->assertSame('A1', $this->entry('seat_blocked', $this->admin->id)['seat']);

        $event = $this->paidEvent(['features' => ['schedule']]);
        $this->postJson(self::FOUNDATION."/entity/store/event_rooms?event={$event->uid}", ['name' => 'Hall A', 'capacity' => 40])->assertCreated();
        $this->entry('room_created', $this->admin->id);
        $form = ['title' => 'Workshop', 'speakers' => 'Bina Sen', 'starts_at' => now()->addMonth()->setTime(18, 0)->format('Y-m-d\TH:i'), 'capacity' => 10];
        $this->postJson(self::FOUNDATION."/entity/store/event_agenda_sessions?event={$event->uid}", $form)->assertCreated();
        $session = $event->agendaSessions()->sole();
        $this->entry('agenda_session_created', $this->admin->id);
        $this->putJson(self::FOUNDATION."/business-entity/update/event-agenda-session/{$session->uid}", ['speakers' => 'Rahul Sen', 'capacity' => 20] + $form)->assertOk();
        $details = $this->entry('agenda_session_changed', $this->admin->id);
        $this->assertSame(['10', '20', 'speakers'], [$details['old.capacity'], $details['new.capacity'], $details['also_changed']]);
        $this->deleteJson(self::FOUNDATION."/business-entity/delete/event-agenda-session/{$session->uid}")->assertOk();
        $this->entry('agenda_session_deleted', $this->admin->id);

        // A code: what it gives, never the code.
        $codes = app(EventCodes::class);
        $code = $codes->create($event, ['name' => 'Pass of Bina', 'what' => 'free', 'code' => 'SPEAKER-7'], (int) $this->admin->id);
        $this->entry('code_created', $this->admin->id);
        $codes->change($code, ['name' => 'Pass of Bina', 'what' => 'free', 'max_uses' => 5, 'status' => 'inactive'], (int) $this->admin->id);
        $details = $this->entry('code_changed', $this->admin->id);
        $this->assertSame(['active', 'inactive', '5'], [$details['old.status'], $details['new.status'], $details['new.max_uses']]);
        $this->assertNothingPersonal('SPEAKER-7');
    }

    public function test_the_attendee_list_downloaded_says_how_many_rows(): void
    {
        $event = $this->makeEvent($this->club);
        foreach ([1, 2] as $i) {
            $event->registrations()->create(['user_id' => $this->memberOf($this->club)->id, 'status' => 'registered', 'name' => 'Rahul Sen', 'email' => 'rahul@example.test']);
        }
        $this->actingAs($this->admin)->get("/events/manage/{$event->uid}/attendees.csv")->assertOk();
        $details = $this->entry('list_downloaded', $this->admin->id);
        $this->assertSame([$event->uid, 'Attendees', '2'], [$details['record'], $details['list'], $details['rows']]);
        $this->assertNothingPersonal();
    }

    public function test_a_deleted_account_is_one_entry_with_a_count(): void
    {
        $rahul = $this->memberOf($this->club);
        foreach (['One', 'Two'] as $title) {
            $this->makeEvent($this->club, ['title' => $title])->registrations()->create(['user_id' => $rahul->id, 'status' => 'registered', 'name' => 'Rahul Sen']);
        }
        \Iquesters\Event\Support\AccountData::erase((int) $rahul->id);
        $details = $this->entry('registration_cancelled', null);
        $this->assertSame(['2', EventActivity::BY_DELETION], [$details['registrations'], $details['cancelled_by']]);
    }

    public function test_every_action_has_words_and_a_page_warns_once(): void
    {
        foreach (EventActivity::ACTIONS as $action => $words) {
            $this->assertSame($words, ActivityLog::text("event.{$action}"));
        }

        $lines = [];
        Events::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines) {
            $lines[] = [$line->level, $line->context['event'] ?? null, $line->context['error'] ?? null];
        });
        PageWarnings::once('prices', 'An event is shown without its prices', new \RuntimeException('No table'), ['event' => 'one']);
        PageWarnings::once('prices', 'An event is shown without its prices', new \RuntimeException('No table'), ['event' => 'two']);
        $this->assertSame([['warning', 'one', 'No table']], $lines);
    }
}
