<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\Author;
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

    /** An event in Manage events: its row, and opened (the view mode of the form event-details). */
    public const EVENT_ROW = 'event.summary';

    public const EVENT_DETAILS = 'event.details';

    /** A venue: its row, and opened (the view mode of the form event-venue). */
    public const VENUE_ROW = 'venue.summary';

    public const VENUE_DETAILS = 'venue.details';

    /** A paid event's codes (free passes, money off). */
    public const CODES = 'event-codes';

    /** Saved venues (Venue and seating). */
    public const VENUES = 'event-venues';

    /** An event's feedback for its screen's wall (Screens). */
    public const WALL = 'event-wall';

    /** Agenda: an event's days, rooms and sessions. */
    public const DAYS = 'event-days';

    public const ROOMS = 'event-rooms';

    public const SESSIONS = 'event-agenda-sessions';

    /** An event's crew, for its admins; and the crew's own small attendee list. */
    public const CREW = 'event-crew';

    public const CREW_ATTENDEES = 'event-crew-attendees';

    /** An event's feedback forms, each opened with its links; and the feedback given on one form. */
    public const FEEDBACK_FORMS = 'event-feedback-forms';

    public const FEEDBACK_FORM_ROW = 'feedback_form.summary';

    public const FEEDBACK_FORM_DETAILS = 'feedback_form.details';

    public const FEEDBACK_RESPONSES = 'event-feedback-responses';

    public const FEEDBACK_RESPONSE_ROW = 'feedback_response.summary';

    public const FEEDBACK_RESPONSE_DETAILS = 'feedback_response.details';

    public static function attendees(): array
    {
        return [
            'entity' => 'event_registrations',
            'history' => true,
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
            'history' => true,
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
            'history' => true,
            'data_url' => '/events/manage/venues/data',
            'row_component' => self::VENUE_ROW,
            // The form's view mode is the component venue.details, with the seat plan in it.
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
            'default_view_mode' => 'inbox',
        ];
    }

    public static function wall(): array
    {
        $press = ['method' => 'PUT', 'url' => '/events/manage/screen/posts/{uid}'];

        return [
            'entity' => 'event_feedback_responses',
            // Replaced per event by the screen page.
            'data_url' => '/events/manage/screen/wall',
            // One press shows or hides a comment, without opening it.
            'row_actions' => [
                ['label' => 'Show', 'icon' => 'fas fa-eye', 'class' => 'btn-outline-success', 'data' => ['wall_status' => EventScreens::SHOWN], 'when' => ['wall_status' => [EventScreens::WAITING, EventScreens::HIDDEN]]] + $press,
                ['label' => 'Hide', 'icon' => 'fas fa-eye-slash', 'class' => 'btn-outline-secondary', 'data' => ['wall_status' => EventScreens::HIDDEN], 'when' => ['wall_status' => [EventScreens::WAITING, EventScreens::SHOWN]]] + $press,
            ],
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

    /** Agenda: an event's days (made from its dates; a row opens the form event-day). */
    public static function days(): array
    {
        return [
            'entity' => 'event_days',
            // Replaced per event by the Days and sessions page.
            'data_url' => '/events/manage/schedule/days',
            'dt-options' => [
                'columns' => [
                    ['data' => 'label', 'title' => 'Day', 'visible' => true, 'link' => true, 'form-schema-uid' => ScheduleForms::DAY, 'orderable' => false],
                    ['data' => 'date_label', 'title' => 'Date', 'visible' => true, 'orderable' => false],
                    ['data' => 'hours_label', 'title' => 'Hours', 'visible' => true, 'orderable' => false],
                    ['data' => 'coming_label', 'title' => 'Coming', 'visible' => true, 'orderable' => false],
                    ['data' => 'checked_in_label', 'title' => 'Checked in', 'visible' => true, 'orderable' => false],
                    ['data' => 'sessions_label', 'title' => 'Sessions', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function rooms(): array
    {
        return [
            'entity' => 'event_rooms',
            'history' => true,
            'data_url' => '/events/manage/schedule/rooms',
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Room', 'visible' => true, 'link' => true, 'form-schema-uid' => ScheduleForms::ROOM, 'orderable' => false],
                    ['data' => 'capacity_label', 'title' => 'Seats', 'visible' => true, 'orderable' => false],
                    ['data' => 'note', 'title' => 'Where', 'visible' => true, 'orderable' => false],
                    ['data' => 'sessions_label', 'title' => 'Sessions', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function sessions(): array
    {
        return [
            'entity' => 'event_agenda_sessions',
            'history' => true,
            'data_url' => '/events/manage/schedule/sessions',
            'dt-options' => [
                'columns' => [
                    ['data' => 'title', 'title' => 'Session', 'visible' => true, 'link' => true, 'form-schema-uid' => ScheduleForms::SESSION, 'orderable' => false],
                    ['data' => 'day_label', 'title' => 'Day', 'visible' => true, 'orderable' => false],
                    ['data' => 'time_label', 'title' => 'Time', 'visible' => true, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true, 'orderable' => false],
                    ['data' => 'room_label', 'title' => 'Room', 'visible' => true, 'orderable' => false],
                    ['data' => 'speakers_label', 'title' => 'Speakers', 'visible' => true, 'orderable' => false],
                    ['data' => 'seats_label', 'title' => 'Seats', 'visible' => true, 'orderable' => false],
                    ['data' => 'checked_in_label', 'title' => 'At the door', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    /** An event's crew (a row opens the form event-crew-edit). */
    public static function crew(): array
    {
        return [
            'entity' => 'event_crew_members',
            'history' => true,
            // One event's: /list/{table}?event={uid} (crewUrl()), also for the form of Add crew.
            'data_url' => '/events/manage/crew/data',
            // Without a module that makes accounts nobody can be added.
            ...(Accounts::available() ? ['create' => ['form' => EventForms::CREW_ADD, 'label' => 'Add crew', 'uid_from' => 'event']] : []),
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Name', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::CREW, 'orderable' => false],
                    ['data' => 'duties_label', 'title' => 'Duties', 'visible' => true, 'orderable' => false],
                    ['data' => 'address', 'title' => 'Email or WhatsApp', 'visible' => true, 'orderable' => false],
                    ['data' => 'signed_in_label', 'title' => 'Signed in', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function feedbackForms(): array
    {
        return [
            'entity' => 'event_feedback_forms',
            'history' => true,
            // One event's: /list/{table}?event={uid} (feedbackFormsUrl()), also for the form that adds one.
            'data_url' => '/events/manage/feedback/forms/data',
            'create' => ['form' => EventForms::FEEDBACK_FORM_ADD, 'label' => 'New feedback form', 'uid_from' => 'event'],
            'row_component' => self::FEEDBACK_FORM_ROW,
            'record' => [['form' => EventForms::FEEDBACK_FORM, 'mode' => 'view']],
            'dt-options' => [
                'columns' => [
                    ['data' => 'title', 'title' => 'Name', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::FEEDBACK_FORM, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true, 'orderable' => false],
                    ['data' => 'finished_label', 'title' => 'Finished', 'visible' => true, 'orderable' => false],
                    ['data' => 'unfinished_label', 'title' => 'Not finished', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 50, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'inbox',
        ];
    }

    public static function feedbackResponses(): array
    {
        return [
            'entity' => 'event_feedback_responses',
            // One form's: /list/{table}?form={uid} (feedbackResponsesUrl()).
            'data_url' => '/events/manage/feedback/responses/data',
            'row_component' => self::FEEDBACK_RESPONSE_ROW,
            'record' => [['form' => EventForms::FEEDBACK_RESPONSE, 'mode' => 'view']],
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Name', 'visible' => true, 'link' => true, 'form-schema-uid' => EventForms::FEEDBACK_RESPONSE, 'orderable' => false],
                    ['data' => 'email', 'title' => 'Email', 'visible' => true, 'orderable' => false],
                    ['data' => 'phone', 'title' => 'Mobile', 'visible' => true, 'orderable' => false],
                    ['data' => 'who_label', 'title' => 'Registered', 'visible' => true, 'orderable' => false],
                    ['data' => 'verified_label', 'title' => 'Verified', 'visible' => true, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true, 'orderable' => false],
                    ['data' => 'sent_at', 'title' => 'When', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'inbox',
        ];
    }

    /** The attendees as crew see them (CrewPageController::row()): nothing to contact anyone, no amounts. */
    public static function crewAttendees(): array
    {
        return [
            'entity' => 'event_registrations',
            // Replaced per event by the crew's attendees page.
            'data_url' => '/events/crew/attendees/data',
            'dt-options' => [
                'columns' => [
                    ['data' => 'name', 'title' => 'Name', 'visible' => true, 'orderable' => false],
                    ['data' => 'people_label', 'title' => 'People', 'visible' => true, 'orderable' => false],
                    ['data' => 'status_label', 'title' => 'Status', 'visible' => true, 'orderable' => false],
                    ['data' => 'checked_in_label', 'title' => 'Checked in', 'visible' => true, 'orderable' => false],
                    ['data' => 'tickets_label', 'title' => 'Ticket', 'visible' => true, 'orderable' => false],
                    ['data' => 'seats_label', 'title' => 'Seat', 'visible' => true, 'orderable' => false],
                    ['data' => 'meals_label', 'title' => 'Meals', 'visible' => true, 'orderable' => false],
                    ['data' => 'days_label', 'title' => 'Day', 'visible' => true, 'orderable' => false],
                ],
                'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
            ],
            'default_view_mode' => 'table',
        ];
    }

    public static function ensureCrew()
    {
        return self::ensure(self::CREW, 'Crew', 'Who helps at an event, and with what', self::crew());
    }

    /** The list page with the crew of one event; null without the screens module. */
    public static function crewUrl(Event $event): ?string
    {
        $table = self::ensureCrew();

        return $table ? url("/list/{$table->uid}").'?event='.$event->uid : null;
    }

    public static function ensureFeedbackForms()
    {
        return self::ensure(self::FEEDBACK_FORMS, 'Feedback forms', 'What an event asks people afterwards', self::feedbackForms());
    }

    public static function ensureFeedbackResponses()
    {
        return self::ensure(self::FEEDBACK_RESPONSES, 'Responses', 'Who gave feedback on a form', self::feedbackResponses());
    }

    /** The list page with the feedback forms of one event; null without the screens module. */
    public static function feedbackFormsUrl(Event $event): ?string
    {
        $table = self::ensureFeedbackForms();

        return $table ? url("/list/{$table->uid}").'?event='.$event->uid : null;
    }

    /** The list page with the feedback given on one form; null without the screens module. */
    public static function feedbackResponsesUrl(EventFeedbackForm $form): ?string
    {
        $table = self::ensureFeedbackResponses();

        return $table ? url("/list/{$table->uid}").'?form='.$form->uid : null;
    }

    public static function ensureCrewAttendees()
    {
        return self::ensure(self::CREW_ATTENDEES, 'Attendees (crew)', 'Who comes to the event, as its crew see it', self::crewAttendees());
    }

    public static function ensureDays()
    {
        return self::ensure(self::DAYS, 'Event days', 'The days of a multi-day event', self::days());
    }

    public static function ensureRooms()
    {
        return self::ensure(self::ROOMS, 'Event rooms', 'Where sessions are', self::rooms());
    }

    public static function ensureSessions()
    {
        return self::ensure(self::SESSIONS, 'Agenda sessions', 'Talks, workshops and more, by day', self::sessions());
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
                ...Author::system(),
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
