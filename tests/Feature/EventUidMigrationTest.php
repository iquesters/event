<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Commerce\Models\Order;
use Iquesters\Commerce\Models\OrderLine;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\Uid;

/** The move to UUIDv7 (2026_12_09_000002_event_uids_to_uuid7): undone, paid orders' lines find their event and registration again. */
class EventUidMigrationTest extends TestCase
{
    public function test_rolling_back_gives_order_lines_their_old_event_and_registration_ids(): void
    {
        $organisation = $this->makeOrganisation();
        $event = $this->makeEvent($organisation);
        $registration = EventRegistration::create(['event_id' => $event->id, 'user_id' => $this->makeUser()->id, 'status' => EventRegistration::STATUS_REGISTERED]);

        // As after the move: each row's old ULID in legacy_uid, its uid the UUID made from it.
        $oldEvent = '01J9Z3KQ5M8X2B7C4D6E8F0G1H';
        $oldRegistration = '01J9Z3KQ5M8X2B7C4D6E8F0G2J';
        DB::table('events')->where('id', $event->id)->update(['legacy_uid' => $oldEvent, 'uid' => Uid::fromLegacy($oldEvent)]);
        DB::table('event_registrations')->where('id', $registration->id)->update(['legacy_uid' => $oldRegistration, 'uid' => Uid::fromLegacy($oldRegistration)]);
        $order = Order::create(['organisation_id' => $organisation->id, 'reference' => 'T-1001', 'status' => 'pending', 'subtotal' => 500, 'total' => 500]);
        $line = OrderLine::create([
            'order_id' => $order->id, 'description' => 'Pass', 'quantity' => 1, 'unit_price' => 500, 'price' => 500, 'line_total' => 500,
            'meta' => ['event' => Uid::fromLegacy($oldEvent), 'registration' => Uid::fromLegacy($oldRegistration), 'note' => 'kept'],
        ]);

        // Rolling back goes newest first: commerce 2.4's notes table is back in order_lines.meta by then.
        $commerce = require dirname((new \ReflectionClass(Order::class))->getFileName(), 3).'/database/migrations/2026_12_22_000002_order_line_meta_to_tables.php';
        $commerce->down();
        try {
            (require __DIR__.'/../../database/migrations/2026_12_09_000002_event_uids_to_uuid7.php')->down();

            $this->assertSame($oldEvent, DB::table('events')->where('id', $event->id)->value('uid'));
            $this->assertSame($oldRegistration, DB::table('event_registrations')->where('id', $registration->id)->value('uid'));
            $meta = json_decode(DB::table('order_lines')->where('id', $line->id)->value('meta'), true);
            $this->assertEquals(['event' => $oldEvent, 'registration' => $oldRegistration, 'note' => 'kept'], $meta);
        } finally {
            $commerce->up();
        }
    }
}
