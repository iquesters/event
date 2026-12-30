<?php

namespace Iquesters\Event\Tests;

use Diglactic\Breadcrumbs\Breadcrumbs;
use Diglactic\Breadcrumbs\ServiceProvider as BreadcrumbsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Iquesters\Commerce\CommerceServiceProvider;
use Iquesters\Event\EventServiceProvider;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\Fixtures\User;
use Iquesters\Foundation\FoundationServiceProvider;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Organisation\Models\Organisation;
use Iquesters\Organisation\OrganisationServiceProvider;
use Iquesters\Organisation\Support\OrganisationRoles;
use Iquesters\UserInterface\UserInterfaceServiceProvider;
use Laravel\Sanctum\SanctumServiceProvider;
use Orchestra\Testbench\Attributes\WithMigration;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionServiceProvider;
use Iquesters\Foundation\Support\Uid;

use function Orchestra\Testbench\load_migration_paths;

#[WithMigration]
abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    /** Foundation's API: the forms of the agenda save there (entity API, business entities). */
    protected const FOUNDATION = '/api/foundation/v1';

    /** Migrating afresh: the old names of the agenda's tables too (AgendaSessionNamesTest). */
    protected $dropViews = true;

    protected function setUp(): void
    {
        parent::setUp();
        // Settings are cached before the test's transaction starts: start clean.
        Cache::flush();
        ConfProvider::forget();
    }

    protected function getPackageProviders($app): array
    {
        return [
            PermissionServiceProvider::class,
            SanctumServiceProvider::class,
            BreadcrumbsServiceProvider::class,
            FoundationServiceProvider::class,
            UserInterfaceServiceProvider::class,
            OrganisationServiceProvider::class,
            CommerceServiceProvider::class,
            EventServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return ['Breadcrumbs' => Breadcrumbs::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('permission.cache.store', 'array');
    }

    /** Only says where they are: the tables are built once a run, and each test's changes are undone (loadMigrationsFrom() rebuilt them for every test). */
    protected function defineDatabaseMigrations(): void
    {
        load_migration_paths($this->app, __DIR__.'/database/migrations');
    }

    /** A form as its page gets it: built now (an event's own), else the saved one. */
    protected function openedForm(string $slug): ?array
    {
        $live = \Iquesters\UserInterface\Support\LiveForms::find($slug);

        return json_decode((string) ($live ? json_encode($live) : \Illuminate\Support\Facades\DB::table('form_schemas')->where('slug', $slug)->value('schema')), true);
    }

    /** One person of a pass checked in (0: who registered), or with $more: ['at' => 'day:…', 'undo' => true]. */
    protected function checkIn(EventRegistration $pass, mixed $person = 0, array $more = []): TestResponse
    {
        return $this->putJson(self::FOUNDATION.'/business-entity/update/event-check-in/'.$pass->uid, ['person' => $person] + $more);
    }

    protected function makeUser(?string $role = null): User
    {
        $user = User::create([
            'name' => 'Test '.Str::random(6),
            'status' => 'active',
            'email' => Str::random(10).'@example.test',
            'password' => bcrypt(Str::random(20)),
        ]);

        if ($role) {
            Role::findOrCreate($role, 'web');
            $user->assignRole($role);
        }

        return $user;
    }

    protected function makeOrganisation(string $name = 'TTVians'): Organisation
    {
        return Organisation::create([
            'uid' => Uid::make(),
            'name' => $name,
            'description' => "{$name} organisation",
            'status' => 'active',
        ]);
    }

    /** A user of the given role who belongs to the organisation (an "admin" member is its admin). */
    protected function memberOf(Organisation $organisation, string $role = 'user'): User
    {
        $user = $this->makeUser($role);
        // An "admin" member is org-admin there (per-organisation role); anyone else a member.
        OrganisationRoles::join($user, $organisation, $role === 'admin' ? 'org-admin' : 'member');

        return $user;
    }

    protected function makeEvent(Organisation $organisation, array $attributes = []): Event
    {
        // The packs as their columns (feature_venue …), as the event form saves them.
        if (array_key_exists('features', $attributes)) {
            $attributes = \Iquesters\Event\Support\EventFeatures::columns((array) $attributes['features']) + array_diff_key($attributes, ['features' => 1]);
        }

        return Event::create($attributes + [
            'organisation_id' => $organisation->id,
            'title' => 'Annual Reunion',
            'starts_at' => now()->addWeek()->setTime(18, 0),
            'status' => Event::STATUS_PUBLISHED,
            'visibility' => Event::VISIBILITY_MEMBERS,
            'registration_open' => true,
        ]);
    }
}
