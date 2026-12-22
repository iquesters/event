<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The kinds of meal come from master data (list "meal"), so a registration's meals are rows, one
 * for each kind, not the two columns veg and non_veg. The counts are copied, then the columns go.
 * down() puts the two columns back; other kinds have no column there, so their counts are lost
 * (each person's own meal stays).
 */
return new class extends Migration
{
    private const KINDS = ['veg', 'non_veg'];

    public function up(): void
    {
        if (! Schema::hasTable('event_registrations')) {
            return;
        }
        if (! Schema::hasTable('event_registration_meals')) {
            Schema::create('event_registration_meals', function (Blueprint $table) {
                $table->id();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                // The choice's key in master data.
                $table->string('meal', 191);
                $table->unsignedSmallInteger('quantity');
                $table->timestamps();
                $table->unique(['registration_id', 'meal']);
            });
        }
        foreach (self::KINDS as $kind) {
            if (! Schema::hasColumn('event_registrations', $kind)) {
                continue;
            }
            DB::table('event_registrations')->where($kind, '>', 0)->select(['id', $kind, 'created_at', 'updated_at'])->chunkById(500, function ($rows) use ($kind) {
                DB::table('event_registration_meals')->insertOrIgnore($rows->map(fn ($row) => [
                    'registration_id' => $row->id, 'meal' => $kind, 'quantity' => (int) $row->{$kind},
                    'created_at' => $row->created_at, 'updated_at' => $row->updated_at,
                ])->all());
            });
            Schema::table('event_registrations', fn (Blueprint $table) => $table->dropColumn($kind));
        }
        // A kind's key can be longer than "non_veg".
        Schema::table('event_registrations', fn (Blueprint $table) => $table->string('meal', 191)->nullable()->change());
        if (Schema::hasTable('event_registration_people')) {
            Schema::table('event_registration_people', fn (Blueprint $table) => $table->string('meal', 191)->nullable()->change());
        }
    }

    /** The "meal" columns stay long: a shorter one could cut a key. */
    public function down(): void
    {
        if (! Schema::hasTable('event_registration_meals')) {
            return;
        }
        foreach (self::KINDS as $kind) {
            if (! Schema::hasColumn('event_registrations', $kind)) {
                Schema::table('event_registrations', fn (Blueprint $table) => $table->unsignedSmallInteger($kind)->default(0)->after('children'));
            }
            DB::table('event_registration_meals')->where('meal', $kind)->chunkById(500, function ($rows) use ($kind) {
                foreach ($rows as $row) {
                    DB::table('event_registrations')->where('id', $row->registration_id)->update([$kind => $row->quantity]);
                }
            });
        }
        Schema::drop('event_registration_meals');
    }
};
