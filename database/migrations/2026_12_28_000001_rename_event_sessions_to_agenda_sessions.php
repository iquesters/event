<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * An "event session" is an "agenda session" now: beside the application's sign-in sessions the
 * old name misled. Its two tables are renamed, with their indexes and foreign keys, and so are
 * the names saved elsewhere: entities, permissions, the activity log, forms and tables. The rows
 * stay as they are.
 *
 * The version before keeps running for up to a minute after this, so the old names stay as views,
 * which it reads and writes as before. The next release drops them. Only where people have
 * registered: "migrate:fresh" leaves views behind.
 *
 * Every step looks at what is there, so it can be run again after it stopped halfway.
 */
return new class extends Migration
{
    private const TABLES = [
        'event_sessions' => 'event_agenda_sessions',
        'event_session_reservations' => 'event_agenda_session_reservations',
    ];

    /** Longer than a name may be (64). */
    private const SHORT = [
        'event_agenda_session_reservations_session_id_registration_id_unique' => 'event_agenda_session_reservations_session_registration_unique',
    ];

    private const ACTIONS = [
        'event.session_created' => 'event.agenda_session_created',
        'event.session_changed' => 'event.agenda_session_changed',
        'event.session_deleted' => 'event.agenda_session_deleted',
    ];

    private const FORMS = [
        'event-session' => 'event-agenda-session',
        'event-session-add' => 'event-agenda-session-add',
        'event-session-reserve' => 'event-agenda-session-reserve',
        'event-session-reserve-one' => 'event-agenda-session-reserve-one',
        'event-session-unreserve' => 'event-agenda-session-unreserve',
    ];

    public function up(): void
    {
        $this->rename(self::TABLES);
        $this->oldNames();
        foreach (self::TABLES as $from => $to) {
            $this->table($from, $to, self::SHORT);
        }
        $this->names(self::TABLES, self::ACTIONS, self::FORMS, ['event-sessions', 'Event sessions'], ['event-agenda-sessions', 'Agenda sessions']);
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $view) {
            if (Schema::hasView($view)) {
                DB::statement('drop view '.$this->quoted($view));
            }
        }
        $this->rename(array_flip(self::TABLES));
        foreach (array_flip(self::TABLES) as $from => $to) {
            $this->table($from, $to, array_flip(self::SHORT));
        }
        $this->names(array_flip(self::TABLES), array_flip(self::ACTIONS), array_flip(self::FORMS), ['event-agenda-sessions', 'Agenda sessions'], ['event-sessions', 'Event sessions']);
    }

    /** Both in one statement: nobody finds only one of them. */
    private function rename(array $tables): void
    {
        $tables = array_filter($tables, fn (string $to, string $from) => Schema::hasTable($from) && ! Schema::hasTable($to), ARRAY_FILTER_USE_BOTH);
        if ($tables) {
            DB::statement('rename table '.implode(', ', array_map(fn (string $from, string $to) => $this->quoted($from).' to '.$this->quoted($to), array_keys($tables), $tables)));
        }
    }

    /** The old names, for the version before. */
    private function oldNames(): void
    {
        if (! Schema::hasTable('event_registrations') || ! DB::table('event_registrations')->exists()) {
            return;
        }
        foreach (self::TABLES as $view => $table) {
            if (Schema::hasTable($table) && ! Schema::hasTable($view)) {
                DB::statement("create or replace sql security invoker view {$this->quoted($view)} as select * from {$this->quoted($table)}");
            }
        }
    }

    private function quoted(string $table): string
    {
        return DB::getQueryGrammar()->wrapTable($table);
    }

    /** Its indexes and foreign keys, under the new name. */
    private function table(string $from, string $to, array $short): void
    {
        if (! Schema::hasTable($to)) {
            return;
        }
        $renamed = function (string $name) use ($from, $to, $short): string {
            $name = $to.substr($short[$name] ?? $name, strlen($from));

            return $short[$name] ?? $name;
        };

        // The new one first, then the old one goes: a foreign key always has its index.
        foreach (Schema::getIndexes($to) as $index) {
            if (! str_starts_with($index['name'], $from.'_')) {
                continue;
            }
            $name = $renamed($index['name']);
            if (! Schema::hasIndex($to, $name)) {
                Schema::table($to, fn (Blueprint $table) => $index['unique'] ? $table->unique($index['columns'], $name) : $table->index($index['columns'], $name));
            }
            // The database may have dropped one it had made for a foreign key by itself.
            if (Schema::hasIndex($to, $index['name'])) {
                Schema::table($to, fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        $keys = Schema::getForeignKeys($to);
        foreach ($keys as $key) {
            if (! str_starts_with($key['name'], $from.'_')) {
                continue;
            }
            $name = $renamed($key['name']);
            if (! in_array($name, array_column($keys, 'name'), true)) {
                Schema::table($to, fn (Blueprint $table) => $table->foreign($key['columns'], $name)
                    ->references($key['foreign_columns'])->on($key['foreign_table'])->onUpdate($key['on_update'])->onDelete($key['on_delete']));
            }
            Schema::table($to, fn (Blueprint $table) => $table->dropForeign($key['name']));
        }
    }

    /**
     * @param  array<string, string>  $tables  old name => new name, as the other two
     * @param  array{0: string, 1: string}  $list  the slug and name of the table schema that lists the sessions
     */
    private function names(array $tables, array $actions, array $forms, array $list, array $newList): void
    {
        foreach ($tables as $from => $to) {
            if (Schema::hasColumn('entities', 'table_name')) {
                DB::table('entities')->where('table_name', $from)->update(['entity_name' => $to, 'slug' => str_replace('_', '-', $to), 'table_name' => $to]);
                DB::table('entities')->where('parent_table', $from)->update(['parent_table' => $to]);
            }
            if (Schema::hasTable('activities')) {
                DB::table('activities')->where('record_type', $from)->update(['record_type' => $to]);
            }
            if (Schema::hasTable('permissions')) {
                foreach (['view', 'create', 'update', 'delete'] as $action) {
                    DB::table('permissions')->where('name', "entity.{$from}.{$action}")->update(['name' => "entity.{$to}.{$action}"]);
                }
            }
        }
        if (Schema::hasTable('activities')) {
            foreach ($actions as $from => $to) {
                DB::table('activities')->where('action', $from)->update(['action' => $to]);
            }
        }
        foreach ($forms as $from => $to) {
            $this->schema('form_schemas', $from, $to, fn (object $row) => ['description' => str_replace($from, $to, (string) $row->description)]);
        }
        $names = [...$tables, ...$forms];
        $this->schema('table_schemas', $list[0], $newList[0], fn (object $row) => [
            'name' => $row->name === $list[1] ? $newList[1] : $row->name,
            // Its entity, and the form a row opens.
            'schema' => str_replace(array_map(fn (string $name) => '"'.$name.'"', array_keys($names)), array_map(fn (string $name) => '"'.$name.'"', array_values($names)), $row->schema),
        ]);

        if (class_exists(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /** A saved form or table gets its new slug; one that has it already stays, and the old one goes. */
    private function schema(string $table, string $from, string $to, Closure $more): void
    {
        $row = Schema::hasTable($table) ? DB::table($table)->where('slug', $from)->first() : null;
        if (! $row) {
            return;
        }
        if (DB::table($table)->where('slug', $to)->exists()) {
            DB::table($table)->where('id', $row->id)->delete();

            return;
        }
        DB::table($table)->where('id', $row->id)->update(['slug' => $to, 'updated_at' => now()] + $more($row));
    }
};
