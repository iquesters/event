<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Iquesters\Event\Database\Seeders\EventSeeder;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventRegistrar;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Models\Module;
use Iquesters\UserInterface\Support\RecordComponents;

class EventTest extends TestCase
{
    public function test_an_organisation_admin_creates_and_publishes_an_event(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));

        // The event-details form's organisation options, then its JSON save.
        $this->getJson('/events/manage/options/organisations')->assertOk()->assertJsonPath('data.1.label', 'TTVians');
        $this->postJson('/events/manage', [
            'organisation_id' => $organisation->id,
            'title' => 'Annual Reunion 2026',
            'type' => 'Reunion',
            'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'),
            'venue' => 'School auditorium',
            'visibility' => 'members',
            'status' => 'published',
            'registration_open' => '1',
            'capacity' => 100,
        ])->assertCreated();

        $event = Event::firstOrFail();
        $this->assertSame('annual-reunion-2026', $event->slug);
        $this->assertSame(Event::STATUS_PUBLISHED, $event->status);
        // The Manage events table's rows (data_url).
        $this->getJson('/events/manage/data')->assertOk()->assertJsonPath('response_schema.data.0.title', 'Annual Reunion 2026');
    }

    public function test_in_person_needs_a_venue_and_online_a_link(): void
    {
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $base = ['organisation_id' => $organisation->id, 'title' => 'Talk', 'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'), 'visibility' => 'members', 'status' => 'draft'];

        $this->postJson('/events/manage', $base + ['location_type' => 'in_person'])->assertStatus(422)->assertJsonValidationErrors('venue');
        $this->postJson('/events/manage', $base + ['location_type' => 'online'])->assertStatus(422)->assertJsonValidationErrors('online_url');

        // Online: the venue and address typed earlier are dropped.
        $this->postJson('/events/manage', $base + ['location_type' => 'online', 'online_url' => 'https://meet.example.com/x', 'venue' => 'Hall', 'address' => 'Somewhere'])->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        $this->assertSame(['online', null, null, 'https://meet.example.com/x'], [$event->location_type, $event->venue, $event->address, $event->online_url]);
        $this->assertTrue($event->isOnline());

        // In person: the link is dropped.
        $this->putJson('/events/manage/'.$event->uid, $base + ['location_type' => 'in_person', 'venue' => 'Hall', 'online_url' => 'https://meet.example.com/x'])->assertOk();
        $this->assertSame(['in_person', 'Hall', null], [$event->fresh()->location_type, $event->fresh()->venue, $event->fresh()->online_url]);
    }

    public function test_covers_uploaded_before_are_put_in_the_shape_and_can_be_put_back(): void
    {
        Storage::fake('public');
        $organisation = $this->makeOrganisation();
        $old = UploadedFile::fake()->image('old.jpg', 800, 800)->store('events/one', 'public');
        $square = $this->makeEvent($organisation, ['cover_image' => $old]);
        $gone = $this->makeEvent($organisation, ['cover_image' => 'events/two/gone.jpg']);
        $migration = require __DIR__.'/../../database/migrations/2026_12_31_000001_fit_event_covers.php';

        $migration->up();
        $fitted = $square->fresh()->cover_image;
        $this->assertSame([1422, 800], array_slice(getimagesizefromstring(Storage::disk('public')->get($fitted)), 0, 2));
        Storage::disk('public')->assertExists($old);
        $this->assertSame('events/two/gone.jpg', $gone->fresh()->cover_image);

        $migration->down();
        $this->assertSame($old, $square->fresh()->cover_image);
        Storage::disk('public')->assertExists($old)->assertMissing($fitted);
    }

    public function test_the_page_look_cover_and_colour(): void
    {
        Storage::fake('public');
        $organisation = $this->makeOrganisation();
        $this->actingAs($this->memberOf($organisation, 'admin'));
        $base = ['organisation_id' => $organisation->id, 'title' => 'Gala', 'starts_at' => now()->addMonth()->format('Y-m-d\TH:i'), 'visibility' => 'public', 'status' => 'published', 'venue' => 'Hall'];

        // A cover image is sent as multipart (the form engine does this when a file is chosen).
        $this->post('/events/manage', $base + ['theme' => '#E11D48', 'maps_url' => 'https://www.google.com/maps/place/Hall/@22.57,88.36,17z', 'cover_image' => UploadedFile::fake()->image('cover.jpg', 800, 800)], ['Accept' => 'application/json'])->assertCreated();
        $event = Event::query()->latest('id')->firstOrFail();
        // Any colour (kept as #rrggbb).
        $this->assertSame('#e11d48', $event->theme);
        Storage::disk('public')->assertExists($event->cover_image);
        // Kept in the shape every page shows, whole: 16:9.
        $this->assertSame([1422, 800], array_slice(getimagesizefromstring(Storage::disk('public')->get($event->cover_image)), 0, 2));
        $this->get('/e/'.$event->uid)->assertOk()->assertSee($event->coverUrl(), false)->assertSee('--theme-from: #e11d48', false)
            // The Google Maps link: the map there, and "Open in Maps".
            ->assertSee('https://maps.google.com/maps?q=22.57%2C88.36&amp;z=16&amp;output=embed', false)->assertSee('Open in Maps')
            // The app's tab icon, and Share instead of Sign in.
            ->assertSee('rel="icon"', false)->assertSee('id="share-event"', false)->assertDontSee('>Sign in<', false);

        // A short share link is followed to its place (once, remembered): the map pins that place, not the typed address.
        \Illuminate\Support\Facades\Http::fake(['maps.app.goo.gl/*' => \Illuminate\Support\Facades\Http::response('', 302, ['Location' => 'https://www.google.com/maps/place/Tribeni+Tissues+Vidyapith/@23.0034738,88.4069033,17z/data=!3m1!4b1!4m6!3m5!8m2!3d23.0034738!4d88.4069033'])]);
        $event->forceFill(['maps_url' => 'https://maps.app.goo.gl/UFSwP3ciwRVW2k4v8'])->save();
        $this->assertSame('https://maps.google.com/maps?q=23.0034738%2C88.4069033&z=16&output=embed', $event->fresh()->mapEmbedUrl());
        $event->fresh()->mapEmbedUrl();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $this->assertSame(['coords' => '22.5,88.3'], Event::mapsPlace('https://maps.google.com/?q=22.5,88.3'));
        $this->assertSame(['name' => 'School Hall'], Event::mapsPlace('https://www.google.com/maps/search/?api=1&query=School+Hall'));
        $event->forceFill(['maps_url' => 'https://www.google.com/maps/place/Hall/@22.57,88.36,17z'])->save();

        // Remove it: the drawn cover again.
        $old = $event->cover_image;
        $this->putJson('/events/manage/'.$event->uid, $base + ['remove_cover' => true])->assertOk();
        $this->assertNull($event->fresh()->cover_image);
        Storage::disk('public')->assertMissing($old);
        $this->putJson('/events/manage/'.$event->uid, $base + ['theme' => 'neon'])->assertStatus(422)->assertJsonValidationErrors('theme');
        // Online: the map link is dropped.
        $this->putJson('/events/manage/'.$event->uid, array_merge($base, ['location_type' => 'online', 'online_url' => 'https://meet.example.com/x', 'maps_url' => 'https://maps.app.goo.gl/x']))->assertOk();
        $this->assertNull($event->fresh()->maps_url);
    }

    public function test_admins_manage_only_their_organisations_events(): void
    {
        $mine = $this->makeOrganisation('Alpha');
        $other = $this->makeOrganisation('Beta');
        $theirs = $this->makeEvent($other, ['title' => 'Beta Gala']);
        $this->actingAs($this->memberOf($mine, 'admin'));

        $this->getJson('/events/manage/data')->assertOk()->assertJsonCount(0, 'response_schema.data');
        $this->get("/events/manage/{$theirs->uid}/edit")->assertNotFound();
        $this->postJson('/events/manage', [
            'organisation_id' => $other->id, 'title' => 'Sneaky', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
            'visibility' => 'members', 'status' => 'draft',
        ])->assertStatus(422)->assertJsonValidationErrors('organisation_id');

        $this->actingAs($this->memberOf($mine))->get('/events/manage')->assertForbidden();
    }

    public function test_with_attendee_pages_on_the_public_site_an_organiser_opens_their_events_here(): void
    {
        // As host.shoz.in: the attendee pages are on another site.
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Foundation\Enums\Module::FOUNDATION)->update(['public_site_url' => 'https://public.example.test']);
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Event\Enums\Module::EVENT)->update(['public_pages' => false]);
        $alpha = $this->makeOrganisation('Alpha');
        $beta = $this->makeOrganisation('Beta');

        // Admin of Alpha and a member of Beta: Events (the members' list) opens Manage events here.
        $organiser = $this->memberOf($alpha, 'admin');
        \Iquesters\Organisation\Support\OrganisationRoles::join($organiser, $beta, 'member');
        $this->actingAs($organiser)->get('/events')->assertRedirect(route('events.manage.index'));

        // Only a member: the public site, as before.
        $this->actingAs($this->memberOf($beta))->get('/events?when=past')->assertRedirect('https://public.example.test/events?when=past');
        // Other attendee pages still go there.
        $event = $this->makeEvent($beta);
        $this->actingAs($organiser)->get('/events/'.$event->uid)->assertRedirect('https://public.example.test/events/'.$event->uid);
    }

    public function test_members_see_published_events_and_register(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['capacity' => 10]);
        $this->makeEvent($organisation, ['title' => 'Secret Draft', 'status' => Event::STATUS_DRAFT]);
        $member = $this->memberOf($organisation);
        $this->actingAs($member);

        $this->get('/events')->assertOk()->assertSee('Annual Reunion')->assertDontSee('Secret Draft');
        $this->get("/events/{$event->uid}")->assertOk()->assertSee('10 of 10 places left');

        // The registration form (form schema) posts JSON.
        $this->postJson("/events/{$event->uid}/register", ['guests' => 2, 'note' => 'Veg'])->assertOk()->assertJsonPath('message', "You're registered.");
        $this->assertSame(7, $event->fresh()->seatsLeft());
        $this->postJson("/events/{$event->uid}/register")->assertStatus(422)->assertJsonPath('message', "You're already registered.");

        $this->deleteJson("/events/{$event->uid}/register")->assertOk();
        $this->assertSame(10, $event->fresh()->seatsLeft());

        // Registering again after cancelling reuses the registration.
        $this->postJson("/events/{$event->uid}/register")->assertOk();
        $this->assertSame(1, EventRegistration::count());
    }

    public function test_others_cannot_see_members_only_events(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);

        $this->actingAs($this->makeUser('user'))->get("/events/{$event->uid}")->assertNotFound();
        $this->get('/e/'.$event->uid)->assertNotFound();
        $this->get('/e/'.$event->slug)->assertNotFound();
    }

    public function test_capacity_deadline_and_cancellation_close_registration(): void
    {
        $organisation = $this->makeOrganisation();
        $registrar = app(EventRegistrar::class);

        $full = $this->makeEvent($organisation, ['title' => 'Small', 'capacity' => 2]);
        $registrar->register($this->memberOf($organisation), $full, 1);
        $this->expectExceptionMessageForRegistration(fn () => $registrar->register($this->memberOf($organisation), $full), 'This event is full.');

        $late = $this->makeEvent($organisation, ['title' => 'Late', 'registration_closes_at' => now()->subDay()]);
        $this->expectExceptionMessageForRegistration(fn () => $registrar->register($this->memberOf($organisation), $late), 'Registration closed on');

        $cancelled = $this->makeEvent($organisation, ['title' => 'Off', 'status' => Event::STATUS_CANCELLED]);
        $this->expectExceptionMessageForRegistration(fn () => $registrar->register($this->memberOf($organisation), $cancelled), 'This event was cancelled.');

        $small = $this->makeEvent($organisation, ['title' => 'Two left', 'capacity' => 2]);
        $this->expectExceptionMessageForRegistration(fn () => $registrar->register($this->memberOf($organisation), $small, 2), 'Only 2 places are left.');
    }

    public function test_public_events_have_a_page_and_anyone_signed_in_may_register(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['visibility' => Event::VISIBILITY_PUBLIC, 'description' => 'Open to all']);

        // The page lives at its uid; an old address by name redirects there.
        $this->get('/e/'.$event->uid)->assertOk()->assertSee('Annual Reunion')->assertSee('Open to all')
            ->assertSee('Hosted by')->assertSee('Register')
            // No cover image: one is drawn in the theme's colours.
            ->assertSee('linear-gradient(135deg, #4f46e5, #7b1dd0)', false)
            // No Google Maps link given: no map, no "Open in Maps".
            ->assertDontSee('Open in Maps')->assertDontSee('output=embed', false);
        $this->get('/e/'.$event->slug)->assertRedirect('/e/'.$event->uid)->assertStatus(301);

        // "Register" leads to the form after signing in or up (?register=1 survives the sign-in)…
        $this->get('/e/'.$event->uid)->assertSee(route('events.show', ['uid' => $event->uid, 'register' => 1]), false);
        // …and the visitor's organisation is remembered (e.g. the membership page then has it chosen).
        $this->assertSame($organisation->uid, session(\Iquesters\Organisation\Support\OrganisationContext::CAME_FROM_KEY));

        $outsider = $this->makeUser('user');
        $this->actingAs($outsider)->postJson("/events/{$event->uid}/register")->assertOk();
    }

    public function test_the_public_page_shows_going_and_interested(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['visibility' => Event::VISIBILITY_PUBLIC]);
        $add = fn (string $status, int $guests = 0) => $event->registrations()->create(['user_id' => $this->makeUser('user')->id, 'status' => $status, 'guests' => $guests]);

        // Nobody yet: no line.
        $this->get('/e/'.$event->uid)->assertOk()->assertDontSee('data-attendance', false);

        // Approved (with guests) → going; paid, being checked → interested; not paid yet or cancelled → neither.
        $add(EventRegistration::STATUS_REGISTERED, 2);
        $add(EventRegistration::STATUS_REGISTERED);
        $add(EventRegistration::STATUS_UNDER_REVIEW, 1);
        $add(EventRegistration::STATUS_AWAITING_PAYMENT, 3);
        $add(EventRegistration::STATUS_CANCELLED);
        $this->get('/e/'.$event->uid)->assertOk()->assertSee('4 going · 2 interested');

        // The word is a setting.
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Event\Enums\Module::EVENT)->update(['interested_word' => 'awaiting confirmation']);
        $this->get('/e/'.$event->uid)->assertOk()->assertSee('4 going · 2 awaiting confirmation');
    }

    public function test_a_visitor_sees_the_event_in_their_browsers_zone_from_the_first_page(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation, ['visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => '2027-01-03 12:30:00']);

        // First page, nothing known yet: the exact moment is in the page, marked for the browser to show
        // in its own zone and format (user-interface's local-time snippet, included on the page).
        $this->get('/e/'.$event->uid)->assertOk()
            ->assertSee('<time datetime="2027-01-03T12:30:00Z" data-local="time" data-zone>', false)
            ->assertSee('js/local-time.js', false); // the snippet that rewrites it

        // From the next page (the browser has said): the server shows it that way, nothing to rewrite.
        $this->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->get('/e/'.$event->uid)->assertOk()
            ->assertSee('<time datetime="2027-01-03T12:30:00Z">6:00 PM IST</time>', false)
            ->assertDontSee('data-local=', false);
    }

    public function test_events_made_before_utc_are_converted_once(): void
    {
        $organisation = $this->makeOrganisation();
        // Made before UTC storage: typed as 6:00 PM India time and stored like that.
        $old = $this->makeEvent($organisation, ['times_utc' => false, 'starts_at' => '2027-01-03 18:00:00', 'registration_closes_at' => '2027-01-02 23:59:00']);
        $new = $this->makeEvent($organisation, ['starts_at' => '2027-02-01 10:00:00']); // already UTC

        $this->artisan('event:times-to-utc', ['zone' => 'Asia/Kolkata', '--dry-run' => true])->assertSuccessful();
        $this->assertSame('2027-01-03 18:00:00', $old->fresh()->getRawOriginal('starts_at')); // dry run: unchanged

        $this->artisan('event:times-to-utc', ['zone' => 'Asia/Kolkata'])->assertSuccessful();
        $old->refresh();
        $this->assertSame(['2027-01-03 12:30:00', '2027-01-02 18:29:00', true], [$old->getRawOriginal('starts_at'), $old->getRawOriginal('registration_closes_at'), $old->times_utc]);
        $this->assertSame('2027-02-01 10:00:00', $new->fresh()->getRawOriginal('starts_at')); // untouched

        // Again: nothing left to convert.
        $this->artisan('event:times-to-utc', ['zone' => 'Asia/Kolkata'])->expectsOutputToContain('Nothing to convert')->assertSuccessful();
        $this->assertSame('2027-01-03 12:30:00', $old->fresh()->getRawOriginal('starts_at'));
        $this->artisan('event:times-to-utc', ['zone' => 'Mars/Base'])->assertFailed();
    }

    public function test_the_organiser_types_times_in_their_own_zone_and_they_are_stored_in_utc(): void
    {
        $organisation = $this->makeOrganisation();
        $admin = $this->memberOf($organisation, 'admin');
        $event = $this->makeEvent($organisation);

        // The edit form's endpoint: the organiser in India types 6:00 PM.
        $this->actingAs($admin)->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')
            ->putJson(route('events.manage.update', $event->uid, false), [
                'organisation_id' => $organisation->id, 'title' => 'Annual Reunion', 'starts_at' => '2027-01-03T18:00',
                'registration_closes_at' => '2027-01-02T23:59', 'venue' => 'School hall', 'visibility' => Event::VISIBILITY_MEMBERS,
                'status' => Event::STATUS_PUBLISHED, 'registration_open' => true,
            ])->assertOk();
        $event->refresh();
        $this->assertSame(['2027-01-03 12:30:00', '2027-01-02 18:29:00'], [$event->getRawOriginal('starts_at'), $event->getRawOriginal('registration_closes_at')]);
    }

    public function test_attendees_and_csv_export(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $member = $this->memberOf($organisation);
        app(EventRegistrar::class)->register($member, $event, 1, 'Veg');

        $this->actingAs($this->memberOf($organisation, 'admin'));
        $this->get("/events/manage/{$event->uid}/attendees")->assertOk()->assertSeeInOrder(['People', '2']);
        // The names: the Attendees table's rows.
        $this->getJson("/events/manage/{$event->uid}/attendees/data")->assertOk()->assertJsonPath('response_schema.data.0.name', $member->name);

        // When they registered: stored in UTC, shown in the viewer's device time zone.
        $event->registrations()->update(['created_at' => '2026-12-01 11:41:00']);
        $this->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->getJson("/events/manage/{$event->uid}/attendees/data")
            ->assertJsonPath('response_schema.data.0.registered_at', '1 Dec, 5:11 PM');

        // The event's start, stored in UTC (6:00 PM in India = 12:30 UTC), shown in each viewer's zone,
        // and in the organiser's own zone in the edit form.
        $event->update(['starts_at' => '2027-01-03 12:30:00']);
        $this->withUnencryptedCookie('iq_tz', 'America/New_York')->get('/events/'.$event->uid)->assertOk()->assertSee('Sun, 3 Jan 2027 · 7:30 AM');
        $this->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->get('/events/'.$event->uid)->assertOk()->assertSee('Sun, 3 Jan 2027 · 6:00 PM');
        $this->assertSame('2027-01-03T18:00', \Iquesters\Foundation\Support\LocalTime::as(['timezone' => 'Asia/Kolkata'], fn () => $event->fresh()->inputTime('starts_at')));

        $csv = $this->get("/events/manage/{$event->uid}/attendees.csv")->assertOk()->streamedContent();
        $this->assertStringContainsString($member->email, $csv);
        $this->assertStringContainsString('Veg', $csv);
    }

    public function test_the_seeder_gives_each_role_its_part(): void
    {
        $this->seed(EventSeeder::class);

        $module = Module::where('name', 'event')->firstOrFail();
        $this->assertEqualsCanonicalizing(['super-admin', 'admin', 'user', 'member'], $module->getAssignedRoles()->pluck('name')->all());
        $this->assertTrue($this->makeUser('user')->can(EventSeeder::USE_PERMISSION));
        $this->assertFalse($this->makeUser('user')->can(EventSeeder::MANAGE_PERMISSION));
        $this->assertTrue($this->makeUser('admin')->can(EventSeeder::MANAGE_PERMISSION));
    }

    public function test_a_list_saved_earlier_shows_events_with_their_components(): void
    {
        $this->seed(EventSeeder::class);
        $table = fn () => DB::table('table_schemas')->where('slug', 'event-manage-table');
        $now = json_decode($table()->value('schema'), true);
        $this->assertSame('event.summary', $now['row_component']);
        $this->assertEquals([['form' => 'event-details', 'mode' => 'view']], $now['record']);
        $form = json_decode(DB::table('form_schemas')->where('slug', 'event-details')->value('schema'), true);
        $this->assertSame('event.details', $form['modes']['view']['component']);
        foreach (['event.summary', 'event.details'] as $key) {
            preg_match('/data-component-bindings>(.*?)<\/script>/s', app(RecordComponents::class)->template($key)['html'], $found);
            $this->assertIsArray(json_decode($found[1], true), $key);
            $this->assertStringContainsString('class="badge text-bg-__TONE__', json_decode($found[1], true)['__STATUS__']['template']);
        }

        // As a live site has it: the buttons, then the form's fields. What an admin set stays.
        $earlier = ['record' => [['html' => '/events/manage/{uid}/links'], ...$now['record']], 'default_view_mode' => 'table'] + $now;
        unset($earlier['row_component']);
        $table()->update(['schema' => json_encode($earlier)]);
        $this->seed(EventSeeder::class);
        $after = json_decode($table()->value('schema'), true);
        $this->assertEquals(['default_view_mode' => 'table'] + $now, $after);

        $table()->update(['schema' => json_encode(['row_component' => 'own.row'] + $after)]);
        $this->seed(EventSeeder::class);
        $this->assertSame('own.row', json_decode($table()->value('schema'), true)['row_component']);
    }

    private function expectExceptionMessageForRegistration(callable $register, string $message): void
    {
        try {
            $register();
            $this->fail("Expected: {$message}");
        } catch (\DomainException $e) {
            $this->assertStringStartsWith($message, $e->getMessage());
        }
    }

    public function test_the_organisations_public_page_lists_its_public_events(): void
    {
        $organisation = $this->makeOrganisation();
        $organisation->setMetaValue(\Iquesters\Organisation\Support\OrganisationProfile::PUBLIC_PAGE, '1');
        $this->makeEvent($organisation, ['title' => 'Alumni Meet 2027', 'visibility' => Event::VISIBILITY_PUBLIC, 'venue' => 'School hall']);
        $this->makeEvent($organisation, ['title' => 'Members-only Quiz']);
        $this->makeEvent($organisation, ['title' => 'Draft Picnic', 'visibility' => Event::VISIBILITY_PUBLIC, 'status' => Event::STATUS_DRAFT]);
        $this->makeEvent($organisation, ['title' => 'Cancelled Walk', 'visibility' => Event::VISIBILITY_PUBLIC, 'status' => Event::STATUS_CANCELLED]);
        $this->makeEvent($organisation, ['title' => 'Last Year Meet', 'visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => now()->subYear()]);
        foreach (range(1, 7) as $i) {
            $this->makeEvent($organisation, ['title' => "Old Meet {$i}", 'visibility' => Event::VISIBILITY_PUBLIC, 'starts_at' => now()->subYears(1 + $i)]);
        }

        // Two tabs (Upcoming 1, Past 6): upcoming public events and the latest 6 past ones, each linking to its public page;
        // members-only, drafts and cancelled stay off.
        $response = $this->get('/o/'.$organisation->uid)->assertOk()
            ->assertSee('data-tab="upcoming"', false)->assertSee('data-tab="past"', false)
            ->assertSee('Alumni Meet 2027')->assertSee('School hall')
            ->assertSee('Last Year Meet')->assertSee('Old Meet 5')->assertDontSee('Old Meet 6')
            ->assertDontSee('Members-only Quiz')->assertDontSee('Draft Picnic')->assertDontSee('Cancelled Walk');
        $meet = Event::query()->where('title', 'Alumni Meet 2027')->sole();
        $response->assertSee('/e/'.$meet->uid, false);

        // Nothing coming up: both tabs still, Past open, Upcoming says so.
        $meet->update(['status' => Event::STATUS_DRAFT]);
        $this->get('/o/'.$organisation->uid)->assertOk()->assertSee('Last Year Meet')->assertSee('data-tab="upcoming"', false)->assertSee('No events coming up right now.');
    }

    public function test_nobody_registers_before_registration_opens(): void
    {
        $organisation = $this->makeOrganisation();
        $registrar = app(EventRegistrar::class);
        $event = $this->makeEvent($organisation, ['title' => 'Later', 'visibility' => Event::VISIBILITY_PUBLIC]);
        $early = $this->memberOf($organisation);
        $registration = $registrar->register($early, $event);
        $event->update(['registration_opens_at' => $opens = now()->addDays(2)->startOfMinute()]);

        $this->expectExceptionMessageForRegistration(fn () => $registrar->register($this->memberOf($organisation), $event->fresh()), 'Registration opens on');
        $this->get('/e/'.$event->uid)->assertOk()->assertSee('Registration opens on');
        $this->getJson('/api/event/v1/public/events/'.$event->uid)->assertOk()
            ->assertJsonFragment(['registration_open' => false, 'registration_opens_at' => $opens->copy()->utc()->format('Y-m-d\TH:i:s\Z')]);
        // Already registered: they still change theirs.
        $registration->savePeople([['name' => 'Asha', 'type' => 'adult']]);
        $this->assertTrue(\Iquesters\Event\Support\EventRegistrationEditor::mayEdit($early, $registration->fresh()));

        $this->travelTo($opens->copy()->addMinute());
        $this->assertNull($event->fresh()->registrationClosedReason());
        $this->getJson('/api/event/v1/public/events/'.$event->uid)->assertJsonFragment(['registration_open' => true, 'registration_opens_at' => null]);
    }

    public function test_the_organiser_sets_when_registration_opens(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $form = ['organisation_id' => $organisation->id, 'title' => 'Annual Reunion', 'starts_at' => '2027-01-03T18:00', 'registration_closes_at' => '2027-01-02T23:59',
            'venue' => 'School hall', 'visibility' => Event::VISIBILITY_MEMBERS, 'status' => Event::STATUS_PUBLISHED, 'registration_open' => true];
        $save = fn (?string $opens) => $this->putJson(route('events.manage.update', $event->uid, false), $form + ['registration_opens_at' => $opens]);
        $this->actingAs($this->memberOf($organisation, 'admin'))->withCredentials()->withUnencryptedCookie('iq_tz', 'Asia/Kolkata');

        $save('2027-01-01T09:00')->assertOk();
        $this->assertSame('2027-01-01 03:30:00', $event->fresh()->getRawOriginal('registration_opens_at'));
        $save('2027-01-03T10:00')->assertStatus(422)->assertJsonValidationErrors('registration_opens_at'); // after the last day
        $save(null)->assertOk();
        $this->assertNull($event->fresh()->registration_opens_at);
    }
}
