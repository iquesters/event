<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Foundation\Support\Uid;

/**
 * The module's generic tables (user-interface table schemas). The Attendees
 * list is one table for every event: the attendees page gives it that event's
 * rows (data-data-url = /events/manage/{event}/attendees/data).
 */
class EventTables
{
    public const ATTENDEES = 'event-attendees';

    public const ATTENDEE_ROW = 'event.attendee';

    /** A paid event's codes (free passes, money off). */
    public const CODES = 'event-codes';

    /** Saved venues (Venue and seating). */
    public const VENUES = 'event-venues';

    /** An event's feedback for its screen's wall (Screens). */
    public const WALL = 'event-wall';

    public static function attendees(): array
    {
        return [
            'entity' => 'event_registrations',
            // Replaced per event by the attendees page.
            'data_url' => '/events/manage/attendees/data',
            // Each row as a card: name, a coloured status badge, the order, people and meals.
            'row_component' => self::ATTENDEE_ROW,
            'record' => [
                ['html' => '/events/manage/registrations/{uid}/summary', 'title' => 'Registration'],
                // Gone on to pay, no payment details sent: let them change who comes again.
                ['form' => EventForms::UNLOCK_REGISTRATION, 'mode' => 'edit', 'title' => 'Let them change it again', 'when' => ['can_unlock' => '1']],
                ['form' => EventForms::ADMIN_CANCEL_REGISTRATION, 'mode' => 'edit', 'title' => 'Cancel this registration', 'when' => ['can_cancel' => '1']],
            ],
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Name', 'visible' => true],
                    ['data' => 'reference', 'title' => 'Order', 'visible' => true],
                    ['data' => 'people_label', 'title' => 'People', 'visible' => true],
                    ['data' => 'meals', 'title' => 'Meals', 'visible' => true, 'orderable' => false],
                    ['data' => 'total_label', 'title' => 'Total', 'visible' => true],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                    ['data' => 'registered_at', 'title' => 'When', 'visible' => true],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'inbox',
        ];
    }

    public static function codes(): array
    {
        return [
            'entity' => 'product_discounts',
            // Replaced per event by the codes page.
            'data_url' => '/events/manage/codes/data',
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'For', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::CODE],
                    ['data' => 'code', 'title' => 'Code', 'visible' => true],
                    ['data' => 'what_label', 'title' => 'Gives', 'visible' => true],
                    ['data' => 'ticket_label', 'title' => 'Ticket', 'visible' => true, 'orderable' => false],
                    ['data' => 'used_label', 'title' => 'Used', 'visible' => true],
                    ['data' => 'until_label', 'title' => 'Until', 'visible' => true],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function venues(): array
    {
        return [
            'entity' => 'event_venues',
            'data_url' => '/events/manage/venues/data',
            'record' => [['form' => EventForms::VENUE, 'mode' => 'view']],
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Venue', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::VENUE],
                    ['data' => 'city', 'title' => 'City', 'visible' => true],
                    ['data' => 'zones_label', 'title' => 'Zones', 'visible' => true, 'orderable' => false],
                    ['data' => 'capacity_label', 'title' => 'Holds', 'visible' => true, 'orderable' => false],
                    ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function wall(): array
    {
        return [
            'entity' => 'event_feedback_responses',
            // Replaced per event by the screen page.
            'data_url' => '/events/manage/screen/wall',
            'dt-options' => [
                'columns' => [
                    ['data' => 'text', 'title' => 'Feedback', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::WALL_POST, 'orderable' => false],
                    ['data' => 'who', 'title' => 'From', 'visible' => true, 'orderable' => false],
                    ['data' => 'rating_label', 'title' => 'Rating', 'visible' => true, 'orderable' => false],
                    ['data' => 'wall_label', 'title' => 'On the screen', 'visible' => true],
                    ['data' => 'sent_at', 'title' => 'Sent', 'visible' => true],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function ensureVenues()
    {
        return self::ensure(self::VENUES, 'Venues', 'Saved venues with their zones and seats', self::venues());
    }

    public static function ensureWall()
    {
        return self::ensure(self::WALL, 'Feedback wall', 'Feedback people agreed to show on the event screen', self::wall());
    }

    /** The Attendees table schema (made or brought up to date), as user-interface's TableSchema. */
    public static function ensureAttendees()
    {
        return self::ensure(self::ATTENDEES, 'Attendees', 'Who registered for the event', self::attendees());
    }

    /** The codes table schema, likewise. */
    public static function ensureCodes()
    {
        return self::ensure(self::CODES, 'Free passes and codes', 'Codes people type when they register', self::codes());
    }

    private static function ensure(string $slug, string $name, string $description, array $table)
    {
        $model = 'Iquesters\UserInterface\Models\TableSchema';
        if (! class_exists($model) || ! Schema::hasTable('table_schemas')) {
            return null;
        }
        $schema = json_encode($table, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $row = DB::table('table_schemas')->where('slug', $slug)->first();
        if (! $row) {
            DB::table('table_schemas')->insert([
                'uid' => Uid::make(),
                'slug' => $slug,
                'name' => $name,
                'description' => $description,
                'schema' => $schema,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } elseif (json_decode((string) $row->schema, true) != $table) {
            DB::table('table_schemas')->where('id', $row->id)->update(['schema' => $schema, 'updated_at' => now()]);
        }

        return $model::query()->where('slug', $slug)->first();
    }
}
