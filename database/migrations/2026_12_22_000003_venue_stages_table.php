<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where the stage is on each arrangement's plan of a venue: a table of its own
     * (event_venue_stages, one row per arrangement), not the JSON column plans (team rule).
     * Every venue is converted, then plans goes; down() puts it back.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_venues')) {
            return;
        }
        if (! Schema::hasTable('event_venue_stages')) {
            Schema::create('event_venue_stages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('venue_id')->constrained('event_venues')->cascadeOnDelete();
                // The arrangement's name (as its zones have it, e.g. "Concert").
                $table->string('arrangement', 60);
                // Its middle and width, in seat widths; its angle; front | thrust | arena; its words.
                $table->decimal('x', 8, 1);
                $table->decimal('y', 8, 1);
                $table->decimal('w', 8, 1)->default(20);
                $table->smallInteger('angle')->default(0);
                $table->string('shape', 10)->default('front');
                $table->string('label', 60)->default('Stage');
                $table->timestamps();
                $table->unique(['venue_id', 'arrangement']);
            });
        }
        if (! Schema::hasColumn('event_venues', 'plans')) {
            return;
        }
        foreach (DB::table('event_venues')->whereNotNull('plans')->get(['id', 'plans']) as $venue) {
            $this->convert($venue);
        }
        Schema::table('event_venues', fn (Blueprint $table) => $table->dropColumn('plans'));
    }

    /** One venue's plans as rows (also used by tools that bring in another app's venues). */
    public function convert(object $venue): void
    {
        $now = now();
        $plans = json_decode((string) $venue->plans, true);
        foreach (is_array($plans) ? $plans : [] as $arrangement => $plan) {
            $stage = is_array($plan['stage'] ?? null) ? $plan['stage'] : null;
            if (! $stage || ! is_numeric($stage['x'] ?? null) || ! is_numeric($stage['y'] ?? null)) {
                continue;
            }
            DB::table('event_venue_stages')->updateOrInsert(['venue_id' => $venue->id, 'arrangement' => mb_substr((string) $arrangement, 0, 60)], [
                'x' => round((float) $stage['x'], 1), 'y' => round((float) $stage['y'], 1), 'w' => round((float) ($stage['w'] ?? 20), 1),
                'angle' => (int) ($stage['angle'] ?? 0),
                'shape' => in_array($stage['shape'] ?? null, ['front', 'thrust', 'arena'], true) ? $stage['shape'] : 'front',
                'label' => mb_substr(trim((string) ($stage['label'] ?? '')) ?: 'Stage', 0, 60),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('event_venues') || ! Schema::hasTable('event_venue_stages')) {
            return;
        }
        if (! Schema::hasColumn('event_venues', 'plans')) {
            Schema::table('event_venues', fn (Blueprint $table) => $table->json('plans')->nullable()->after('maps_url'));
        }
        foreach (DB::table('event_venue_stages')->get()->groupBy('venue_id') as $venueId => $stages) {
            $plans = [];
            foreach ($stages as $stage) {
                $plans[$stage->arrangement]['stage'] = ['x' => (float) $stage->x, 'y' => (float) $stage->y, 'w' => (float) $stage->w,
                    'angle' => (int) $stage->angle, 'shape' => $stage->shape, 'label' => $stage->label];
            }
            DB::table('event_venues')->where('id', $venueId)->update(['plans' => json_encode($plans, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
        Schema::dropIfExists('event_venue_stages');
    }
};
