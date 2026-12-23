<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The first day and time people can register (UTC). Empty: open straight away, as before. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('events', 'registration_opens_at')) {
            Schema::table('events', fn (Blueprint $table) => $table->dateTime('registration_opens_at')->nullable()->after('registration_open'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('events', 'registration_opens_at')) {
            Schema::table('events', fn (Blueprint $table) => $table->dropColumn('registration_opens_at'));
        }
    }
};
