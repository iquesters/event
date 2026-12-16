<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\UidUpgrade;

/**
 * Event, registration and feedback uids, and the event and registration uids in paid orders' lines, become UUIDv7 (foundation Support\Uid):
 * each old ULID becomes its UUID by the fixed rule, and is kept in `legacy_uid`.
 * Nothing is deleted, and it can run again.
 */
return new class extends Migration
{
    private const TABLES = ['events', 'event_registrations', 'event_feedback_responses'];

    public function up(): void
    {
        UidUpgrade::tables(self::TABLES);

        // The event and registration a paid order's lines are for (commerce order_lines.meta,
        // written by this module), so a registration still finds its order lines.
        UidUpgrade::jsonKeys('order_lines', 'meta', ['event', 'registration']);
    }

    public function down(): void
    {
        // First the order lines' event and registration uids (while the new uids are still there to match).
        UidUpgrade::restoreJsonKeys('order_lines', 'meta', ['event', 'registration'], ['events', 'event_registrations']);
        UidUpgrade::restore(self::TABLES);
    }
};
