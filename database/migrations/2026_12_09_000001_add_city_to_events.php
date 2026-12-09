<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The city an event happens in (in person, or in person and online), for the public
 * list's City filter. Optional: events made before have none until the organiser adds it;
 * nothing else changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('events') || Schema::hasColumn('events', 'city')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            $table->string('city', 100)->nullable()->after('address')->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'city')) {
            Schema::table('events', function (Blueprint $table) {
                $table->dropIndex(['city']);
                $table->dropColumn('city');
            });
        }
    }
};
