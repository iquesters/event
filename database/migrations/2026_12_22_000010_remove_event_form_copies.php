<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Support\EventForms;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;

/**
 * The forms of one event are built when they are opened (EventForms::live()): the copies saved
 * for every event go. They hold nothing of their own; down() builds and saves them again, with
 * new uids (they are named by their slug, never by uid).
 */
return new class extends Migration
{
    /** A slug's end: an event's uid (UUID, or the ULID it had before). Not "event-registration-cancel". */
    private const UID = '(?:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-z]{26})';

    public function up(): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }
        foreach (array_keys(EventForms::live()) as $prefix) {
            $copies = DB::table('form_schemas')->where('slug', 'like', $prefix.'%')->pluck('slug', 'id')
                ->filter(fn ($slug) => preg_match('/^'.preg_quote($prefix, '/').self::UID.'$/i', (string) $slug));
            foreach ($copies->keys()->chunk(200) as $ids) {
                DB::table('form_schemas')->whereIn('id', $ids->all())->delete();
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('form_schemas') || ! Schema::hasTable('events')) {
            return;
        }
        Event::query()->with('organisation')->lazyById(50)->each(function (Event $event) {
            foreach (EventForms::live() as $prefix => [$name, $build]) {
                // As they were saved: the corrections' forms for a paid event, feedback once it has questions.
                if ((str_contains($prefix, '-edit-') && ! $event->is_paid) || ($prefix === 'event-feedback-' && ! $event->feedbackQuestions()->exists())) {
                    continue;
                }
                $slug = $prefix.strtolower($event->uid);
                if (DB::table('form_schemas')->where('slug', $slug)->exists() || ! ($schema = EventForms::liveSchema($event, $build))) {
                    continue;
                }
                DB::table('form_schemas')->insert([
                    ...Author::system(),
                    'uid' => Uid::make(),
                    'slug' => $slug,
                    'name' => $name.': '.Str::limit($event->title, 80),
                    'description' => "Event module form ({$slug}); rebuilt by the module",
                    'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'status' => 'active',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }
};
