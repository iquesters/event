<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Testing\StopsMigrations;

/** An event session is an agenda session now: the tables and every saved name move there and back, and the rows stay. */
class AgendaSessionNamesTest extends TestCase
{
    use StopsMigrations;

    /** @return array{0: object, 1: list<object>} the rename, and the migrations after it, taken back */
    private function before(): array
    {
        $later = array_map($this->migration(...), ['2026_12_28_000002_add_agenda_to_event_agenda_sessions', '2026_12_28_000003_create_event_agenda_session_metas_table', '2026_12_28_000004_create_event_agenda_changes_tables']);
        foreach (array_reverse($later) as $migration) {
            $migration->down();
        }

        return [$this->migration('2026_12_28_000001_rename_event_sessions_to_agenda_sessions'), $later];
    }

    /** Nobody waits for a deploy: until the old containers are gone, version 1.15.0 reads and writes the tables under their old names. */
    public function test_the_version_before_goes_on_with_the_old_names(): void
    {
        [$rename, $later] = $this->before();
        $views = fn () => array_map(fn (string $name) => Schema::hasView($name), ['event_sessions', 'event_session_reservations']);
        $rename->down();
        $rename->up();
        // Nobody registered yet: no app is running on it, and "migrate:fresh" would trip over them.
        $this->assertSame([false, false], $views());
        $rename->down();
        $event = $this->oldRow('events', []);
        $registration = $this->oldRow('event_registrations', ['event_id' => $event]);
        $this->stopAndRunAgain($rename, '/^create or replace.*`event_session_reservations`/');
        $this->assertSame([true, true], $views());
        foreach ($later as $migration) {
            $migration->up();
        }

        // Its statements: a session made, changed, locked and counted, seats reserved, fewer of them, given back.
        $session = OldSession::create(['uid' => '019b0000-0000-7000-8000-000000000001', 'event_id' => $event, 'title' => 'Workshop', 'starts_at' => '2027-01-03 05:30:00', 'capacity' => 20, 'created_by' => 1]);
        $this->assertSame($session->id, DB::table('event_agenda_sessions')->where('title', 'Workshop')->value('id'));
        $session->update(['title' => 'Book workshop']);
        DB::transaction(function () use ($session, $registration) {
            $locked = OldSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->assertSame('Book workshop', $locked->title);
            $this->assertSame(0, (int) $locked->reservations()->where('registration_id', '!=', $registration)->sum('seats'));
            OldReservation::create(['session_id' => $session->id, 'registration_id' => $registration, 'seats' => 3]);
        });
        OldReservation::query()->where('registration_id', $registration)->where('seats', '>', 2)->update(['seats' => 2]);
        $this->assertSame([2, 2], [(int) OldSession::query()->withSum('reservations as reserved_seats', 'seats')->sole()->reserved_seats, (int) DB::table('event_agenda_session_reservations')->sum('seats')]);
        $this->assertSame(1, OldReservation::query()->whereIn('registration_id', [$registration])->delete());
        $this->assertSame(0, DB::table('event_agenda_session_reservations')->count());
        // What the new version wrote; deleting a session frees its seats.
        DB::table('event_agenda_session_reservations')->insert(['session_id' => $session->id, 'registration_id' => $registration, 'seats' => 1]);
        $this->assertSame(1, $session->reservations()->count());
        $session->delete();
        $this->assertSame([0, 0], [DB::table('event_agenda_sessions')->count(), DB::table('event_agenda_session_reservations')->count()]);

        foreach (array_reverse($later) as $migration) {
            $migration->down();
        }
        $rename->down();
        $this->assertSame([[false, false], true], [$views(), Schema::hasTable('event_sessions')]);
    }

    public function test_there_and_back_with_rows(): void
    {
        [$rename, $later] = $this->before();
        $this->stopAndRunAgain($rename, '/drop foreign key/', 'down');
        $this->assertStructure('event_sessions', 'event_session_reservations', 'event_session_reservations_session_id_registration_id_unique');

        // As the older version left them.
        $event = $this->oldRow('events', []);
        $day = $this->oldRow('event_days', ['event_id' => $event]);
        $session = $this->oldRow('event_sessions', ['event_id' => $event, 'day_id' => $day, 'title' => 'Workshop', 'capacity' => 20]);
        $registration = $this->oldRow('event_registrations', ['event_id' => $event]);
        $this->oldRow('event_session_reservations', ['session_id' => $session, 'registration_id' => $registration, 'seats' => 2]);
        $kept = [(array) DB::table('event_sessions')->find($session), (array) DB::table('event_session_reservations')->where('session_id', $session)->first()];
        foreach (['entities', 'activities', 'permissions', 'form_schemas', 'table_schemas'] as $table) {
            DB::table($table)->delete();
        }
        $this->oldRow('entities', ['entity_name' => 'event_sessions', 'slug' => 'event-sessions', 'table_name' => 'event_sessions', 'parent_table' => 'events', 'ref_module' => null]);
        $this->oldRow('entities', ['entity_name' => 'session_notes', 'slug' => 'session-notes', 'table_name' => 'session_notes', 'parent_table' => 'event_sessions', 'ref_module' => null]);
        $this->oldRow('activities', ['action' => 'event.session_changed', 'record_type' => 'event_sessions']);
        $this->oldRow('activities', ['action' => 'auth.session_ended', 'record_type' => 'users']);
        $this->oldRow('permissions', ['name' => 'entity.event_sessions.view', 'guard_name' => 'web']);
        foreach (['event-session', 'event-session-reserve-one', 'event-days'] as $slug) {
            $this->oldRow('form_schemas', ['slug' => $slug, 'description' => "Event module form ({$slug}); rebuilt by the module", 'schema' => '{}']);
        }
        $this->oldRow('table_schemas', ['slug' => 'event-sessions', 'name' => 'Event sessions', 'schema' => '{"entity":"event_sessions","columns":[{"title":"Session","form-schema-uid":"event-session"}]}']);
        $names = $this->names();

        $this->stopAndRunAgain($rename, '/drop index/');
        $this->assertStructure('event_agenda_sessions', 'event_agenda_session_reservations', 'event_agenda_session_reservations_session_registration_unique');
        $this->assertSame($kept, [(array) DB::table('event_agenda_sessions')->find($session), (array) DB::table('event_agenda_session_reservations')->where('session_id', $session)->first()]);
        $moved = [
            'entities' => ['event_agenda_sessions event-agenda-sessions event_agenda_sessions events', 'session_notes session-notes session_notes event_agenda_sessions'],
            'activities' => ['event.agenda_session_changed event_agenda_sessions', 'auth.session_ended users'],
            'permissions' => ['entity.event_agenda_sessions.view'],
            'form_schemas' => [
                'event-agenda-session Event module form (event-agenda-session); rebuilt by the module',
                'event-agenda-session-reserve-one Event module form (event-agenda-session-reserve-one); rebuilt by the module',
                'event-days Event module form (event-days); rebuilt by the module',
            ],
            'table_schemas' => ['event-agenda-sessions Agenda sessions {"entity":"event_agenda_sessions","columns":[{"title":"Session","form-schema-uid":"event-agenda-session"}]}'],
        ];
        // MySQL keeps JSON with a space after each colon and comma.
        $this->assertSame($moved, array_replace($now = $this->names(), ['table_schemas' => str_replace(['": ', ', "'], ['":', ',"'], $now['table_schemas'])]));
        // The new columns and tables come after it.
        foreach ($later as $migration) {
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn('event_agenda_sessions', 'is_fixed') && Schema::hasTable('event_agenda_session_metas'));

        foreach (array_reverse($later) as $migration) {
            $migration->down();
        }
        $rename->down();
        $this->assertStructure('event_sessions', 'event_session_reservations', 'event_session_reservations_session_id_registration_id_unique');
        $this->assertSame($names, $this->names());
        $this->assertSame($kept, [(array) DB::table('event_sessions')->find($session), (array) DB::table('event_session_reservations')->where('session_id', $session)->first()]);

        $this->stopAndRunAgain($rename, '/update `form_schemas`/');
        $this->assertSame($moved, $this->names());
    }

    /** The tables, their indexes and foreign keys, all under the same name. */
    private function assertStructure(string $sessions, string $reservations, string $unique): void
    {
        foreach (['event_sessions', 'event_agenda_sessions'] as $table) {
            $this->assertSame($table === $sessions, Schema::hasTable($table), $table);
        }
        $indexes = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns', 'name')->sortKeys()->all();
        $sorted = fn (array $expected) => collect($expected)->sortKeys()->all();
        $keys = fn (string $table) => collect(Schema::getForeignKeys($table))->map(fn (array $key) => [$key['name'], $key['foreign_table'], $key['on_delete']])->sort()->values()->all();

        $this->assertSame($sorted([
            'primary' => ['id'], "{$sessions}_day_id_foreign" => ['day_id'], "{$sessions}_event_id_starts_at_index" => ['event_id', 'starts_at'],
            "{$sessions}_room_id_foreign" => ['room_id'], "{$sessions}_uid_unique" => ['uid'],
        ]), $indexes($sessions));
        $this->assertSame($sorted([
            'primary' => ['id'], "{$reservations}_registration_id_foreign" => ['registration_id'], $unique => ['session_id', 'registration_id'],
        ]), $indexes($reservations));
        $this->assertSame([["{$sessions}_day_id_foreign", 'event_days', 'set null'], ["{$sessions}_event_id_foreign", 'events', 'cascade'], ["{$sessions}_room_id_foreign", 'event_rooms', 'set null']], $keys($sessions));
        $this->assertSame([["{$reservations}_registration_id_foreign", 'event_registrations', 'cascade'], ["{$reservations}_session_id_foreign", $sessions, 'cascade']], $keys($reservations));
    }

    /** @return array<string, list<string>> */
    private function names(): array
    {
        $rows = fn (string $table, string ...$columns) => DB::table($table)->orderBy('id')->get($columns)->map(fn (object $row) => implode(' ', (array) $row))->all();

        return [
            'entities' => $rows('entities', 'entity_name', 'slug', 'table_name', 'parent_table'),
            'activities' => $rows('activities', 'action', 'record_type'),
            'permissions' => $rows('permissions', 'name'),
            'form_schemas' => $rows('form_schemas', 'slug', 'description'),
            'table_schemas' => $rows('table_schemas', 'slug', 'name', 'schema'),
        ];
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}

/** As in version 1.15.0. */
class OldSession extends Model
{
    protected $table = 'event_sessions';

    protected $guarded = [];

    public function reservations(): HasMany
    {
        return $this->hasMany(OldReservation::class, 'session_id');
    }
}

class OldReservation extends Model
{
    protected $table = 'event_session_reservations';

    protected $guarded = [];
}
