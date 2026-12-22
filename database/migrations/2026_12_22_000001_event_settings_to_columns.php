<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Uid;

return new class extends Migration
{
    /** The feature packs, each a yes/no column "feature_{key}" (Support\EventFeatures::PACKS). */
    private const PACKS = ['schedule', 'venue', 'sponsors', 'on_site', 'screens', 'engagement', 'online', 'merchandise', 'stay'];

    private const SCREEN_DEFAULTS = ['wall' => true, 'approve' => true, 'rating' => true, 'qr' => true, 'seconds' => 10, 'theme' => 'dark'];

    /**
     * An event's settings as normal columns and tables, not JSON (team rule: an entity table has
     * no JSON column). paid_settings becomes child_age, ask_donation, with_membership, the meal_*
     * columns and the event_tickets table; features one yes/no column per pack; screen the
     * screen_* columns and the event_screen_slides table. Every event is converted, then the
     * JSON columns go. down() puts them back from the columns.
     */
    public function up(): void
    {
        if (! Schema::hasTable('events')) {
            return;
        }

        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'child_age')) {
                // Children up to and including this age take the tickets "for children".
                $table->unsignedTinyInteger('child_age')->default(5)->after('is_paid');
                // Ask people registering for an optional donation.
                $table->boolean('ask_donation')->default(false)->after('child_age');
                // Registering is also joining the organisation (a ticket with membership).
                $table->boolean('with_membership')->default(false)->after('ask_donation');
                // Food: off | included | paid (Support\EventMeals); null: as before the setting
                // (a paid event "included", a free one "off").
                $table->string('meal_mode', 10)->nullable()->after('with_membership');
                $table->decimal('meal_price', 12, 2)->nullable()->after('meal_mode');
                $table->boolean('meal_required')->default(false)->after('meal_price');
                // The paid meal's commerce product.
                $table->unsignedBigInteger('meal_product_id')->nullable()->after('meal_required');
            }
            $after = 'meal_product_id';
            foreach (self::PACKS as $pack) {
                if (! Schema::hasColumn('events', "feature_{$pack}")) {
                    $table->boolean("feature_{$pack}")->default(false)->after($after);
                }
                $after = "feature_{$pack}";
            }
            if (! Schema::hasColumn('events', 'screen_message')) {
                // The screen for the hall (Support\EventScreens).
                $table->string('screen_message', 120)->nullable();
                $table->boolean('screen_wall')->default(true);
                $table->boolean('screen_approve')->default(true);
                $table->boolean('screen_rating')->default(true);
                $table->boolean('screen_qr')->default(true);
                $table->unsignedSmallInteger('screen_seconds')->default(10);
                $table->string('screen_theme', 10)->default('dark');
            }
        });

        if (! Schema::hasTable('event_tickets')) {
            Schema::create('event_tickets', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                // Its commerce product (what is sold).
                $table->unsignedBigInteger('product_id')->index();
                $table->string('name');
                $table->decimal('price', 12, 2)->default(0);
                // How many can be sold (null: no limit).
                $table->unsignedInteger('quantity_limit')->nullable();
                // What comes with it, e.g. "Lunch, T-shirt".
                $table->string('includes')->nullable();
                // everyone | adults | children
                $table->string('ticket_for', 10)->default('everyone');
                // both | in_person | online (an "In person and online" event)
                $table->string('attend', 10)->default('both');
                $table->boolean('admin_only')->default(false);
                // Early bird: cheaper until a time (UTC), for the first so many, or both.
                $table->decimal('early_price', 12, 2)->nullable();
                $table->dateTime('early_until')->nullable();
                $table->unsignedInteger('early_first')->nullable();
                $table->string('early_label', 60)->nullable();
                // Seating: the zone's uid, or a price category ("cat:Gold").
                $table->string('zone', 80)->nullable();
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
                $table->index(['event_id', 'sort']);
            });
        }

        if (! Schema::hasTable('event_screen_slides')) {
            Schema::create('event_screen_slides', function (Blueprint $table) {
                $table->id();
                $table->string('uid', 36)->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->string('title', 80);
                $table->string('text', 400)->nullable();
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
                $table->index(['event_id', 'sort']);
            });
        }

        $columns = array_values(array_filter(['paid_settings', 'features', 'screen'], fn ($c) => Schema::hasColumn('events', $c)));
        if ($columns === []) {
            return;
        }
        DB::table('events')->select(['id', ...$columns])->orderBy('id')->chunkById(200, function ($events) {
            foreach ($events as $event) {
                $this->convert($event);
            }
        });

        Schema::table('events', fn (Blueprint $table) => $table->dropColumn($columns));
    }

    /** One event's JSON as columns and rows (also used by tools that bring in another app's events). */
    public function convert(object $event): void
    {
        $paid = $this->decode($event->paid_settings ?? null);
        $features = $this->decode($event->features ?? null);
        $screen = $this->decode($event->screen ?? null);
        $meal = is_array($paid['meal'] ?? null) ? $paid['meal'] : [];

        $values = [];
        if (array_key_exists('child_age', $paid) && is_numeric($paid['child_age'])) {
            $values['child_age'] = max(0, min(255, (int) $paid['child_age']));
        }
        $values['ask_donation'] = (bool) ($paid['ask_donation'] ?? false);
        $values['with_membership'] = (bool) ($paid['with_membership'] ?? false);
        if (in_array($meal['mode'] ?? null, ['off', 'included', 'paid'], true)) {
            $values['meal_mode'] = $meal['mode'];
        }
        $values['meal_price'] = is_numeric($meal['price'] ?? null) && (float) $meal['price'] > 0 ? round((float) $meal['price'], 2) : null;
        $values['meal_required'] = (bool) ($meal['required'] ?? false);
        $values['meal_product_id'] = ! empty($meal['product_id']) ? (int) $meal['product_id'] : null;
        foreach (self::PACKS as $pack) {
            $values["feature_{$pack}"] = in_array($pack, $features, true);
        }
        if ($screen !== []) {
            $values += [
                'screen_message' => is_string($screen['message'] ?? null) && trim($screen['message']) !== '' ? mb_substr(trim($screen['message']), 0, 120) : null,
                'screen_wall' => (bool) ($screen['wall'] ?? self::SCREEN_DEFAULTS['wall']),
                'screen_approve' => (bool) ($screen['approve'] ?? self::SCREEN_DEFAULTS['approve']),
                'screen_rating' => (bool) ($screen['rating'] ?? self::SCREEN_DEFAULTS['rating']),
                'screen_qr' => (bool) ($screen['qr'] ?? self::SCREEN_DEFAULTS['qr']),
                'screen_seconds' => max(1, (int) ($screen['seconds'] ?? self::SCREEN_DEFAULTS['seconds'])),
                'screen_theme' => in_array($screen['theme'] ?? null, ['dark', 'light'], true) ? $screen['theme'] : self::SCREEN_DEFAULTS['theme'],
            ];
        }
        DB::table('events')->where('id', $event->id)->update($values);

        $now = now();
        DB::table('event_tickets')->where('event_id', $event->id)->delete();
        foreach (array_values(array_filter((array) ($paid['tickets'] ?? []), 'is_array')) as $sort => $t) {
            if (empty($t['product_id'])) {
                continue;
            }
            $early = is_array($t['early'] ?? null) ? $t['early'] : [];
            DB::table('event_tickets')->insert([
                'uid' => Uid::make(),
                'event_id' => $event->id,
                'product_id' => (int) $t['product_id'],
                'name' => mb_substr(trim((string) ($t['name'] ?? '')), 0, 255),
                'price' => round((float) ($t['price'] ?? 0), 2),
                'quantity_limit' => isset($t['limit']) && $t['limit'] !== '' && $t['limit'] !== null ? max(0, (int) $t['limit']) : null,
                'includes' => trim((string) ($t['includes'] ?? '')) ?: null,
                'ticket_for' => in_array($t['for'] ?? null, ['everyone', 'adults', 'children'], true) ? $t['for'] : 'everyone',
                'attend' => in_array($t['attend'] ?? null, ['both', 'in_person', 'online'], true) ? $t['attend'] : 'both',
                'admin_only' => (bool) ($t['admin_only'] ?? false),
                'early_price' => is_numeric($early['price'] ?? null) ? round((float) $early['price'], 2) : null,
                'early_until' => ! empty($early['until']) ? \Carbon\CarbonImmutable::parse((string) $early['until'], 'UTC')->utc()->format('Y-m-d H:i:s') : null,
                'early_first' => (int) ($early['first'] ?? 0) > 0 ? (int) $early['first'] : null,
                'early_label' => is_numeric($early['price'] ?? null) ? (trim((string) ($early['label'] ?? '')) ?: null) : null,
                'zone' => trim((string) ($t['zone'] ?? '')) ?: null,
                'sort' => (int) ($t['sort'] ?? $sort),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('event_screen_slides')->where('event_id', $event->id)->delete();
        foreach (array_values(array_filter((array) ($screen['slides'] ?? []), 'is_array')) as $sort => $slide) {
            if (trim((string) ($slide['title'] ?? '')) === '') {
                continue;
            }
            DB::table('event_screen_slides')->insert([
                'uid' => Uid::make(),
                'event_id' => $event->id,
                'title' => mb_substr(trim((string) $slide['title']), 0, 80),
                'text' => trim((string) ($slide['text'] ?? '')) !== '' ? mb_substr(trim((string) $slide['text']), 0, 400) : null,
                'sort' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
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
        if (! Schema::hasTable('events') || ! Schema::hasColumn('events', 'child_age')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            if (! Schema::hasColumn('events', 'paid_settings')) {
                $table->json('paid_settings')->nullable()->after('is_paid');
            }
            if (! Schema::hasColumn('events', 'features')) {
                $table->json('features')->nullable()->after('paid_settings');
            }
            if (! Schema::hasColumn('events', 'screen')) {
                $table->json('screen')->nullable()->after('screen_key');
            }
        });

        DB::table('events')->orderBy('id')->chunkById(200, function ($events) {
            foreach ($events as $event) {
                $tickets = Schema::hasTable('event_tickets')
                    ? DB::table('event_tickets')->where('event_id', $event->id)->orderBy('sort')->orderBy('id')->get()->map(fn ($t) => [
                        'product_id' => (int) $t->product_id, 'name' => $t->name, 'price' => (float) $t->price,
                        'limit' => $t->quantity_limit === null ? null : (int) $t->quantity_limit, 'includes' => $t->includes,
                        'for' => $t->ticket_for, 'attend' => $t->attend, 'admin_only' => (bool) $t->admin_only,
                        'early' => $t->early_price === null ? null : [
                            'label' => $t->early_label ?: 'Early bird', 'price' => (float) $t->early_price,
                            'until' => $t->early_until ? \Carbon\CarbonImmutable::parse($t->early_until, 'UTC')->format('Y-m-d\TH:i:s\Z') : null,
                            'first' => $t->early_first === null ? null : (int) $t->early_first,
                        ],
                        'zone' => $t->zone, 'sort' => (int) $t->sort,
                    ])->all()
                    : [];
                $paid = ['child_age' => (int) $event->child_age, 'ask_donation' => (bool) $event->ask_donation, 'with_membership' => (bool) $event->with_membership];
                if ($tickets) {
                    $paid = ['tickets' => $tickets] + $paid;
                }
                if ($event->meal_mode !== null || $event->meal_product_id !== null) {
                    $paid['meal'] = ['mode' => $event->meal_mode ?? 'off', 'price' => (float) ($event->meal_price ?? 0), 'required' => (bool) $event->meal_required,
                        'product_id' => $event->meal_product_id === null ? null : (int) $event->meal_product_id];
                }
                $features = array_values(array_filter(self::PACKS, fn ($pack) => (bool) $event->{"feature_{$pack}"}));
                $slides = Schema::hasTable('event_screen_slides')
                    ? DB::table('event_screen_slides')->where('event_id', $event->id)->orderBy('sort')->orderBy('id')->get()
                        ->map(fn ($s) => ['title' => $s->title, 'text' => $s->text])->all()
                    : [];
                $screen = ['message' => $event->screen_message, 'slides' => $slides, 'wall' => (bool) $event->screen_wall, 'approve' => (bool) $event->screen_approve,
                    'rating' => (bool) $event->screen_rating, 'qr' => (bool) $event->screen_qr, 'seconds' => (int) $event->screen_seconds, 'theme' => $event->screen_theme];
                $screenChanged = $screen['message'] !== null || $slides !== [] || array_diff_assoc(array_map('strval', array_intersect_key($screen, self::SCREEN_DEFAULTS)), array_map('strval', self::SCREEN_DEFAULTS)) !== [];
                DB::table('events')->where('id', $event->id)->update([
                    'paid_settings' => json_encode($paid, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'features' => $features ? json_encode($features) : null,
                    'screen' => $screenChanged ? json_encode($screen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                ]);
            }
        });

        Schema::dropIfExists('event_screen_slides');
        Schema::dropIfExists('event_tickets');
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn([
                'child_age', 'ask_donation', 'with_membership', 'meal_mode', 'meal_price', 'meal_required', 'meal_product_id',
                ...array_map(fn ($pack) => "feature_{$pack}", self::PACKS),
                'screen_message', 'screen_wall', 'screen_approve', 'screen_rating', 'screen_qr', 'screen_seconds', 'screen_theme',
            ]);
        });
    }
};
