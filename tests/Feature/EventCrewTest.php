<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventCrewDuty;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Tests\Fakes\FakeAccounts;
use Iquesters\Event\Tests\Fakes\FakeNotifications;
use Iquesters\Event\Tests\Fakes\WithCrew;
use Iquesters\Event\Tests\Fixtures\User;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\MasterList;

/** An event's admin adds, changes and removes its crew (EventCrewRules), and who is invited. */
class EventCrewTest extends TestCase
{
    use WithCrew;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startWithCrew();
        FakeNotifications::listen();
        $this->event = $this->makeEvent($this->club, ['title' => 'Annual Meet', 'meal_mode' => 'included', 'venue' => 'Library']);
        $this->actingAs($this->admin);
    }

    private function save(string $method, EventCrewMember $member, array $data = [])
    {
        return $this->json($method, self::FOUNDATION.'/business-entity/'.($method === 'DELETE' ? 'delete' : 'update').'/'.EventCrewRules::CREW.'/'.$member->uid, $data);
    }

    public function test_someone_without_an_account_is_added_by_email_with_an_unverified_account_and_invited(): void
    {
        $this->add($this->event)->assertCreated()
            ->assertJsonPath('message', "Added. We're sending the invitation.")
            ->assertJsonMissingPath('response_schema.data.redirect_url');

        $ravi = User::query()->where('email', 'ravi@example.test')->firstOrFail();
        $this->assertSame('Ravi Kumar', $ravi->name);
        $this->assertNull($ravi->email_verified_at);
        $member = EventCrewMember::query()->with('duties')->sole();
        $this->assertSame([$this->event->id, $ravi->id, 'active', $this->admin->id], [$member->event_id, $member->user_id, $member->status, (int) $member->created_by]);
        $this->assertSame(['check_in', 'food'], $member->duties->pluck('duty')->all());
        // Being crew is no membership.
        $this->assertFalse($ravi->organisations()->exists());

        $message = collect(FakeNotifications::$sent)->sole();
        $this->assertSame(['event.crew.added', $this->club->id], [$message['type'], $message['organisation']]);
        $this->assertSame(['email' => 'ravi@example.test', 'phone' => null, 'name' => 'Ravi Kumar', 'user_id' => $ravi->id], $message['recipient']);
        $this->assertSame(['Annual Meet', 'Library', 'Check-in, Food', 'ravi@example.test', route('events.crew.show', $this->event->uid)],
            [$message['variables']['event'], $message['variables']['place'], $message['variables']['duties'], $message['variables']['address'], $message['variables']['crew_url']]);

        // The log: what they may do, never who they are.
        $entry = Activity::query()->with('metas')->where('action', 'event.crew_added')->sole()->toJson();
        $this->assertStringContainsString('check_in, food', $entry);
        $this->assertStringNotContainsStringIgnoringCase('ravi', $entry);
    }

    public function test_a_mobile_number_is_invited_on_the_mobile_only_and_the_list_shows_no_whole_address(): void
    {
        // An account with both; the admin typed the mobile only.
        $asha = $this->makeUser('user');
        $asha->forceFill(['name' => 'Asha Rao', 'email' => 'asha.rao@example.test', 'phone' => '+919800000001', 'email_verified_at' => now()])->save();

        $this->add($this->event, ['contact' => '+919800000001', 'name' => 'Somebody Else'])->assertCreated()
            ->assertJsonPath('message', 'Added. If your WhatsApp messages are off, send the link yourself.');
        // They keep their own name and account.
        $this->assertSame('Asha Rao', $asha->fresh()->name);
        $message = collect(FakeNotifications::$sent)->sole();
        $this->assertSame([null, '+919800000001', '+919800000001'], [$message['recipient']['email'], $message['recipient']['phone'], $message['variables']['address']]);

        $this->add($this->event, ['contact' => '+919800000002', 'name' => 'Meera Das', 'duties' => ['attendees']])->assertCreated();
        $answer = $this->getJson("/events/manage/crew/data?event={$this->event->uid}")->assertOk();
        $this->assertSame([['Asha Rao', 'Check-in, Food', null], ['Meera Das', 'See attendees', 'Has not signed in yet']],
            array_map(fn ($row) => [$row['name'], $row['duties_label'], $row['signed_in_label']], $answer->json('response_schema.data')));
        // The kind of address the admin typed, never the email of someone they know by mobile.
        $this->assertSame(['******0001', '******0002'], array_column($answer->json('response_schema.data'), 'address'));
        $this->assertStringNotContainsString('example.test', $answer->getContent());
        // Someone added by email is shown by that, also when they have a mobile.
        $ravi = $this->makeUser('user');
        $ravi->forceFill(['email' => 'ravi@example.test', 'phone' => '+919800000003'])->save();
        $this->add($this->event, ['contact' => 'ravi@example.test'])->assertCreated()->assertJsonPath('response_schema.data.address', 'ra**@example.test');
        foreach (['asha.rao@example.test', '9800000001', '9800000002'] as $whole) {
            $this->assertStringNotContainsString($whole, $answer->getContent());
        }
    }

    public function test_someone_new_reads_the_time_in_the_organisers_zone(): void
    {
        $this->event->update(['starts_at' => '2027-01-03 04:30:00']);
        LocalTime::preferencesUsing(fn () => ['timezone' => 'Asia/Kolkata']);
        try {
            $this->add($this->event)->assertCreated();
        } finally {
            LocalTime::preferencesUsing(null);
        }
        $this->assertStringContainsString('10:00 AM IST', FakeNotifications::$sent[0]['variables']['date']);
    }

    public function test_a_member_of_the_organisation_can_be_crew(): void
    {
        $member = $this->memberOf($this->club);
        $this->add($this->event, ['contact' => $member->email])->assertCreated();
        $this->assertTrue(EventCrewMember::query()->where('user_id', $member->id)->exists());
    }

    public function test_what_is_wrong_is_said_at_its_field_and_saves_nothing_not_even_the_account(): void
    {
        $users = User::query()->count();
        $this->add($this->event, ['contact' => 'nonsense'])->assertStatus(422)->assertJsonPath('response_schema.errors.contact.0', 'Please enter an email address, or a WhatsApp number with its country code.');
        $this->add($this->event, ['duties' => []])->assertStatus(422)->assertJsonPath('response_schema.errors.duties.0', 'Tick at least one.');
        $this->add($this->event, ['name' => ''])->assertStatus(422);
        $this->add($this->event, ['duties' => ['everything']])->assertStatus(422);
        // Refused after the account was made: it is gone again.
        ConfProvider::from(Module::EVENT)->crew_per_event_max = 0;
        $this->add($this->event)->assertStatus(409)->assertJsonPath('message', 'This event has its 0 crew.');
        $this->assertSame([$users, 0, []], [User::query()->count(), EventCrewMember::query()->count(), FakeNotifications::$sent]);
    }

    public function test_the_same_person_twice_and_one_more_than_the_limit_are_refused(): void
    {
        $this->assertSame(20, (int) ConfProvider::from(Module::EVENT)->crew_per_event_max);
        ConfProvider::from(Module::EVENT)->crew_per_event_max = 2;
        $this->add($this->event)->assertCreated();
        $this->add($this->event)->assertStatus(422)->assertJsonPath('response_schema.errors.contact.0', 'Ravi Kumar is already in the crew.');
        $this->add($this->event, ['contact' => 'two@example.test'])->assertCreated();
        $this->add($this->event, ['contact' => 'three@example.test'])->assertStatus(409)->assertJsonPath('message', 'This event has its 2 crew.');

        // Someone removed doesn't count.
        $this->save('DELETE', EventCrewMember::query()->first())->assertOk();
        $this->add($this->event, ['contact' => 'three@example.test'])->assertCreated();
        // Each event counts its own.
        $this->add($this->makeEvent($this->club), ['duties' => ['check_in']])->assertCreated();
    }

    public function test_duties_are_changed_and_someone_removed_can_be_added_again(): void
    {
        $this->add($this->event)->assertCreated();
        $member = EventCrewMember::query()->sole();
        $kept = $member->duties()->where('duty', MasterList::id('event_crew_duty', 'food'))->value('id');

        $this->save('PUT', $member, ['duties' => ['food', 'attendees']])->assertOk()->assertJsonPath('response_schema.data.duties_label', 'See attendees, Food');
        $this->assertEqualsCanonicalizing(['food', 'attendees'], $member->duties()->pluck('duty')->all());
        $this->assertSame($kept, $member->duties()->get()->firstWhere('duty', 'food')->id);
        $this->save('PUT', $member, ['duties' => []])->assertStatus(422);

        $this->save('DELETE', $member)->assertOk()->assertJsonPath('message', 'Removed from the crew.');
        // Really gone, with the duties; the account stays.
        $this->assertSame([0, 0], [DB::table('event_crew_members')->count(), DB::table('event_crew_duties')->count()]);
        $this->assertTrue(User::query()->where('email', 'ravi@example.test')->exists());
        $this->add($this->event)->assertCreated();
        $this->assertSame(['event.crew_added', 'event.crew_changed', 'event.crew_removed', 'event.crew_added'],
            Activity::query()->where('action', 'like', 'event.crew%')->orderBy('id')->pluck('action')->all());
        // Only being added sends a message.
        $this->assertCount(2, FakeNotifications::$sent);
    }

    public function test_only_duties_the_event_has_are_offered_and_one_whose_feature_is_off_meanwhile_stays(): void
    {
        $duties = fn (string $uid) => array_column($this->getJson("/events/manage/crew/duties/{$uid}")->assertOk()->json('data'), 'value');
        $this->assertSame(['attendees', 'check_in', 'food'], $duties($this->event->uid));
        $this->assertSame(['attendees', 'check_in'], $duties($this->makeEvent($this->club)->uid));
        $all = $this->makeEvent($this->club, ['features' => ['schedule', 'screens'], 'meal_mode' => 'included']);
        $this->assertSame(['attendees', 'check_in', 'food', 'agenda', 'screen'], $duties($all->uid));
        $this->add($this->event, ['duties' => ['agenda']])->assertStatus(422);

        $this->add($all, ['duties' => ['food', 'screen']])->assertCreated();
        $member = EventCrewMember::query()->sole();
        $this->assertSame($duties($all->uid), $duties($member->uid));
        $all->update(['feature_screens' => false]);
        $this->save('PUT', $member, ['duties' => ['check_in']])->assertOk()->assertJsonPath('response_schema.data.duties', ['check_in']);
        $this->assertEqualsCanonicalizing(['check_in', 'screen'], $member->duties()->pluck('duty')->all());
    }

    public function test_nobody_else_gets_to_the_crew_of_an_event(): void
    {
        $this->add($this->event)->assertCreated();
        $member = EventCrewMember::query()->sole();
        $crew = $this->crew($this->event, ['attendees', 'check_in', 'food']);
        $others = $this->memberOf($this->makeOrganisation('Others'), 'admin');

        foreach ([$others, $crew, $this->memberOf($this->club)] as $user) {
            $this->actingAs($user);
            foreach (["/events/manage/crew/data?event={$this->event->uid}", "/events/manage/crew/data/{$member->uid}", "/events/manage/crew/duties/{$this->event->uid}"] as $url) {
                $this->assertContains($this->get($url)->getStatusCode(), [403, 404], $url);
            }
            $this->add($this->event, ['contact' => 'x@example.test'])->assertNotFound();
            $this->save('PUT', $member, ['duties' => ['food']])->assertNotFound();
            $this->save('DELETE', $member)->assertNotFound();
        }
        $this->assertSame(2, EventCrewMember::query()->count());
        $this->assertSame(5, EventCrewDuty::query()->count());
    }

    public function test_the_crew_are_on_the_standard_list_page_with_its_own_add_button(): void
    {
        $list = EventTables::crewUrl($this->event);
        $this->assertMatchesRegularExpression('#/list/[^/]+\?event='.$this->event->uid.'$#', $list);
        $this->get("/events/manage/{$this->event->uid}/links")->assertOk()->assertSee($list, false)
            ->assertSee(route('events.crew.show', $this->event->uid), false)->assertSee('Copy crew link');
        $this->get($list)->assertOk()->assertSee('data-form="event-crew-add"', false)->assertSee('data-uid="'.$this->event->uid.'"', false)->assertSee('Add crew');

        $form = $this->openedForm('event-crew-add');
        $this->assertSame(['contact', 'name', 'duties'], array_column($form['fields'], 'id'));
        $this->assertSame('Email or WhatsApp number', $form['fields'][0]['label']);
        $this->assertStringContainsString('country code', $form['fields'][0]['helperText']);

        // The rows of one event only; without an event there are none.
        $this->add($this->event)->assertCreated()->assertJsonMissingPath('response_schema.data.redirect_url');
        $member = EventCrewMember::query()->sole();
        $this->getJson("/events/manage/crew/data/{$member->uid}")->assertOk()->assertJsonPath('response_schema.data.uid', $member->uid);
        foreach (['', '?event=', '?event[]='.$this->event->uid] as $query) {
            $this->getJson("/events/manage/crew/data{$query}")->assertNotFound();
        }

        // Without a module that makes accounts: no button, and nothing breaks.
        FakeAccounts::forget();
        $this->get(EventTables::crewUrl($this->event))->assertOk()->assertDontSee('Add crew');
        $this->add($this->event)->assertNotFound();
    }
}
