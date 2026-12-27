<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How people book an event: here (own, as before), or on the organiser's own booking
 * site (external): its link, the button's words and the price as typed.
 */
return new class extends Migration
{
    private const COLUMNS = ['booking_mode', 'booking_url', 'booking_label', 'booking_price_text'];

    public function up(): void
    {
        if (Schema::hasColumn('events', 'booking_mode')) {
            return;
        }
        Schema::table('events', function (Blueprint $table) {
            $table->string('booking_mode', 20)->default('own')->after('registration_closes_at');
            $table->string('booking_url', 500)->nullable()->after('booking_mode');
            $table->string('booking_label', 30)->nullable()->after('booking_url');
            $table->string('booking_price_text', 40)->nullable()->after('booking_label');
        });
    }

    public function down(): void
    {
        $there = array_values(array_filter(self::COLUMNS, fn (string $column) => Schema::hasColumn('events', $column)));
        if ($there) {
            Schema::table('events', fn (Blueprint $table) => $table->dropColumn($there));
        }
    }
};
