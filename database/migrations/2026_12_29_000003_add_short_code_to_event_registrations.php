<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Support\TicketCode;

return new class extends Migration
{
    /** A ticket's 6-character code, typed in where scanning doesn't work (Support\TicketCode). Every registration there is gets one. */
    public function up(): void
    {
        if (! Schema::hasColumn('event_registrations', 'short_code')) {
            Schema::table('event_registrations', function (Blueprint $table) {
                $table->string('short_code', 6)->nullable()->after('uid');
                $table->unique(['event_id', 'short_code']);
            });
        }

        DB::table('event_registrations')->whereNull('short_code')->select(['id', 'event_id'])->chunkById(500, function ($registrations) {
            foreach ($registrations as $registration) {
                DB::table('event_registrations')->where('id', $registration->id)->update(['short_code' => TicketCode::make((int) $registration->event_id)]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropUnique(['event_id', 'short_code']);
            $table->dropColumn('short_code');
        });
    }
};
