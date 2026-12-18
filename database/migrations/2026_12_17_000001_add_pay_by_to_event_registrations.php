<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The time to book (event setting booking_minutes): a registration waiting for payment
 * where places are limited has a pay_by; payment details not sent by then, it's cancelled
 * and its seats and places are free again (cancel_reason "Not paid in time"). Columns only:
 * registrations made before keep no time limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            if (! Schema::hasColumn('event_registrations', 'pay_by')) {
                $table->timestamp('pay_by')->nullable()->after('status');
                $table->index(['status', 'pay_by']);
            }
            if (! Schema::hasColumn('event_registrations', 'cancel_reason')) {
                $table->string('cancel_reason', 120)->nullable()->after('pay_by');
            }
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            if (Schema::hasColumn('event_registrations', 'pay_by')) {
                $table->dropIndex(['status', 'pay_by']);
                $table->dropColumn('pay_by');
            }
            if (Schema::hasColumn('event_registrations', 'cancel_reason')) {
                $table->dropColumn('cancel_reason');
            }
        });
    }
};
