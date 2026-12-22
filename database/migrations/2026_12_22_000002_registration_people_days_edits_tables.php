<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Author;

return new class extends Migration
{
    /** A person's values kept as columns; anything else (membership details) becomes their metas. */
    private const COLUMNS = ['role', 'name', 'email', 'phone', 'gender', 'meal', 'attend_mode', 'age_group', 'relation', 'member',
        'ticket_id', 'ticket', 'ticket_product_id', 'with_membership', 'meal_price', 'seat', 'seat_label', 'gate'];

    /** What each text column holds. */
    private const LENGTHS = ['email' => 255, 'phone' => 40, 'gender' => 30, 'meal' => 30, 'attend_mode' => 12, 'relation' => 40, 'ticket' => 255,
        'seat' => 60, 'seat_label' => 255, 'gate' => 255];

    /** Worked out while registering, never kept. */
    private const PASSING = ['seat_key', 'seat_zone', 'seat_category', 'ticket_zone'];

    /**
     * A registration's lists in tables of their own, not JSON (team rule): its people
     * (event_registration_people, one row each, the registrant first; their membership details
     * as metas), the days they come (event_registration_days; none: every day) and the changes
     * made to it (event_registration_edits). Every registration is converted, then the JSON
     * columns go; down() puts them back.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_registrations')) {
            return;
        }

        if (! Schema::hasTable('event_registration_people')) {
            Schema::create('event_registration_people', function (Blueprint $table) {
                $table->id();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                // 0: the person registering; their guests after them, in order (seats name them by it).
                $table->unsignedSmallInteger('position');
                $table->string('role', 12)->default('guest');
                $table->string('name');
                $table->string('email')->nullable();
                $table->string('phone', 40)->nullable();
                $table->string('gender', 30)->nullable();
                $table->string('meal', 30)->nullable();
                // Their own way on an "In person and online" event (empty: the registration's).
                $table->string('attend_mode', 12)->nullable();
                $table->string('age_group', 10)->default('adult');
                // A guest's relation to the person registering.
                $table->string('relation', 40)->nullable();
                // Joining the organisation with it.
                $table->boolean('member')->default(false);
                // The ticket they chose (its product), its name, and the product they got.
                $table->unsignedBigInteger('ticket_id')->nullable();
                $table->string('ticket')->nullable();
                $table->unsignedBigInteger('ticket_product_id')->nullable();
                $table->boolean('with_membership')->default(false);
                // What they paid for their meal (it can't be dropped or added once paid).
                $table->decimal('meal_price', 12, 2)->nullable();
                // Venue and seating: their seat, in words, and its gate.
                $table->string('seat', 60)->nullable();
                $table->string('seat_label')->nullable();
                $table->string('gate')->nullable();
                $table->timestamps();
                $table->unique(['registration_id', 'position']);
                $table->index('email');
            });
        }

        if (! Schema::hasTable('event_registration_person_metas')) {
            Schema::create('event_registration_person_metas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ref_parent')->constrained('event_registration_people')->cascadeOnDelete();
                // e.g. member_details.summary, member_input.school_year (another module's fields).
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->string('status', 20)->default('active');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['ref_parent', 'meta_key']);
            });
        }

        if (! Schema::hasTable('event_registration_days')) {
            Schema::create('event_registration_days', function (Blueprint $table) {
                $table->id();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                $table->foreignId('day_id')->constrained('event_days')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['registration_id', 'day_id']);
            });
        }

        if (! Schema::hasTable('event_registration_edits')) {
            Schema::create('event_registration_edits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                // Who changed it (their name as it was), and whether as an organiser.
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('by_name')->nullable();
                $table->boolean('admin')->default(false);
                // What changed, one change per line ("Guest 1 meal: Veg → Non-veg").
                $table->text('what_changed');
                $table->timestamps();
                $table->index(['registration_id', 'created_at']);
            });
        }

        $columns = array_values(array_filter(['people', 'days', 'edit_history'], fn ($c) => Schema::hasColumn('event_registrations', $c)));
        if ($columns === []) {
            return;
        }
        DB::table('event_registrations')->select(['id', 'event_id', ...$columns])->orderBy('id')->chunkById(200, function ($registrations) {
            foreach ($registrations as $registration) {
                // Whole or not at all; again after a stop halfway: once.
                DB::transaction(fn () => $this->convert($registration));
            }
        });

        Schema::table('event_registrations', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    /** One registration's JSON as rows (also used by tools that bring in another app's registrations). */
    public function convert(object $registration): void
    {
        $now = now();
        foreach (['event_registration_people', 'event_registration_days', 'event_registration_edits'] as $table) {
            DB::table($table)->where('registration_id', $registration->id)->delete();
        }
        foreach (array_values(array_filter($this->decode($registration->people ?? null), 'is_array')) as $position => $person) {
            $person = array_diff_key($person, array_flip(self::PASSING));
            $row = ['registration_id' => $registration->id, 'position' => $position, 'created_at' => $now, 'updated_at' => $now];
            foreach (self::COLUMNS as $column) {
                $row[$column] = $person[$column] ?? null;
            }
            $row['role'] = is_string($row['role']) && $row['role'] !== '' ? mb_substr($row['role'], 0, 12) : ($position === 0 ? 'registrant' : 'guest');
            foreach (self::LENGTHS as $column => $length) {
                $row[$column] = is_scalar($row[$column]) ? mb_substr((string) $row[$column], 0, $length) : null;
            }
            $row['name'] = mb_substr(trim((string) $row['name']), 0, 255);
            $row['age_group'] = $row['age_group'] === 'child' ? 'child' : 'adult';
            $row['member'] = (bool) $row['member'];
            $row['with_membership'] = (bool) $row['with_membership'];
            $row['ticket_id'] = $row['ticket_id'] ? (int) $row['ticket_id'] : null;
            $row['ticket_product_id'] = $row['ticket_product_id'] ? (int) $row['ticket_product_id'] : null;
            $row['meal_price'] = is_numeric($row['meal_price']) ? round((float) $row['meal_price'], 2) : null;
            $id = DB::table('event_registration_people')->insertGetId($row);

            $metas = [];
            foreach (Arr::dot(array_diff_key($person, array_flip(self::COLUMNS))) as $key => $value) {
                if ($value === null || $value === [] || is_object($value)) {
                    continue;
                }
                $metas[] = ['ref_parent' => $id, 'meta_key' => mb_substr((string) $key, 0, 191), 'meta_value' => is_bool($value) ? ($value ? '1' : '0') : (string) $value,
                    'status' => 'active', 'created_at' => $now, 'updated_at' => $now, ...Author::system()];
            }
            if ($metas) {
                DB::table('event_registration_person_metas')->insert($metas);
            }
        }

        $days = $this->decode($registration->days ?? null);
        if ($days !== []) {
            $known = DB::table('event_days')->where('event_id', $registration->event_id)->whereIn('id', array_map('intval', $days))->pluck('id')->all();
            DB::table('event_registration_days')->insert(array_map(fn ($day) => ['registration_id' => $registration->id, 'day_id' => $day,
                'created_at' => $now, 'updated_at' => $now], array_values(array_unique(array_map('intval', $known)))));
        }

        foreach (array_values(array_filter($this->decode($registration->edit_history ?? null), 'is_array')) as $edit) {
            $at = is_string($edit['at'] ?? null) ? strtotime($edit['at']) : false;
            $at = $at ? gmdate('Y-m-d H:i:s', $at) : $now;
            DB::table('event_registration_edits')->insert([
                'registration_id' => $registration->id,
                'user_id' => ! empty($edit['by']) ? (int) $edit['by'] : null,
                'by_name' => isset($edit['by_name']) ? mb_substr((string) $edit['by_name'], 0, 255) : null,
                'admin' => (bool) ($edit['admin'] ?? false),
                'what_changed' => implode("\n", array_map('strval', (array) ($edit['changes'] ?? []))),
                'created_at' => $at,
                'updated_at' => $at,
            ]);
        }
    }

    private function decode(mixed $json): array
    {
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : [];
    }

    public function down(): void
    {
        if (! Schema::hasTable('event_registrations') || ! Schema::hasTable('event_registration_people')) {
            return;
        }
        Schema::table('event_registrations', function (Blueprint $table) {
            if (! Schema::hasColumn('event_registrations', 'people')) {
                $table->json('people')->nullable();
            }
            if (! Schema::hasColumn('event_registrations', 'days')) {
                $table->json('days')->nullable();
            }
            if (! Schema::hasColumn('event_registrations', 'edit_history')) {
                $table->json('edit_history')->nullable();
            }
        });

        DB::table('event_registrations')->select('id')->orderBy('id')->chunkById(200, function ($registrations) {
            foreach ($registrations as $registration) {
                $people = [];
                foreach (DB::table('event_registration_people')->where('registration_id', $registration->id)->orderBy('position')->get() as $row) {
                    $person = ['member_details' => [], 'member_input' => []];
                    foreach (self::COLUMNS as $column) {
                        $person[$column] = $row->{$column};
                    }
                    $person['member'] = (bool) $person['member'];
                    $person['with_membership'] = (bool) $person['with_membership'];
                    $person['ticket_id'] = $person['ticket_id'] === null ? null : (int) $person['ticket_id'];
                    $person['ticket_product_id'] = $person['ticket_product_id'] === null ? null : (int) $person['ticket_product_id'];
                    $person['meal_price'] = $person['meal_price'] === null ? null : (float) $person['meal_price'];
                    $person = array_filter($person, fn ($value, $key) => $value !== null || ! in_array($key, ['attend_mode', 'ticket', 'ticket_product_id', 'meal_price', 'seat', 'seat_label', 'gate'], true), ARRAY_FILTER_USE_BOTH);
                    $metas = DB::table('event_registration_person_metas')->where('ref_parent', $row->id)->pluck('meta_value', 'meta_key')->all();
                    $people[] = array_replace_recursive($person, Arr::undot($metas));
                }
                $days = DB::table('event_registration_days')->where('registration_id', $registration->id)->orderBy('day_id')->pluck('day_id')->map(fn ($id) => (int) $id)->all();
                $edits = DB::table('event_registration_edits')->where('registration_id', $registration->id)->orderBy('created_at')->orderBy('id')->get()
                    ->map(fn ($edit) => ['at' => CarbonImmutable::parse($edit->created_at, 'UTC')->toIso8601String(), 'by' => $edit->user_id === null ? null : (int) $edit->user_id,
                        'by_name' => $edit->by_name, 'admin' => (bool) $edit->admin, 'changes' => $edit->what_changed === '' ? [] : explode("\n", $edit->what_changed)])->all();
                DB::table('event_registrations')->where('id', $registration->id)->update([
                    'people' => $people ? json_encode($people, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'days' => $days ? json_encode($days) : null,
                    'edit_history' => $edits ? json_encode($edits, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                ]);
            }
        });

        Schema::dropIfExists('event_registration_edits');
        Schema::dropIfExists('event_registration_days');
        Schema::dropIfExists('event_registration_person_metas');
        Schema::dropIfExists('event_registration_people');
    }
};
