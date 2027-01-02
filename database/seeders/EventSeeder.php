<?php

namespace Iquesters\Event\Database\Seeders;

use Illuminate\Support\Facades\DB;
use Iquesters\Event\Http\Controllers\EventManageController;
use Iquesters\Event\Models\EventAgendaChange;
use Iquesters\Event\Models\EventAgendaSession;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventMealServing;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\EventCrew;
use Iquesters\Event\Support\EventCrewRules;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\EventTables;
use Iquesters\Foundation\Database\Seeders\BaseSeeder;
use Iquesters\Foundation\Models\Module;
use Iquesters\Foundation\Services\BusinessEntity\BusinessEntityService;
use Iquesters\Foundation\Support\MasterList;
use Spatie\Permission\Models\Role;
use Iquesters\UserInterface\Support\TableComponents;

class EventSeeder extends BaseSeeder
{
    /** Sees "Manage events" (data still limited to the organisations they manage). */
    public const MANAGE_PERMISSION = 'manage-events';

    /** Sees "Events". */
    public const USE_PERMISSION = 'use-events';

    /** Who sees the Events module (organisation admins use the "admin" role). */
    public const MODULE_ROLES = ['super-admin', 'admin', 'user', 'member'];

    /** An event opened in Manage events: the form's view mode, which is the component event.details (its menus are a part of it). */
    private const EVENT_RECORD = [
        ['form' => 'event-details', 'mode' => 'view'],
    ];

    protected string $moduleName = 'event';

    protected string $description = 'event module: organisations publish events and members register';

    protected array $metas = [
        'module_icon' => 'fas fa-calendar-days',
        'module_sidebar_menu' => [
            [
                'key' => 'events',
                'icon' => 'fas fa-calendar-check',
                'label' => 'Events',
                'route' => 'events.index',
                'permission' => self::USE_PERMISSION,
                'children' => [
                    ['key' => 'upcoming', 'icon' => 'fas fa-calendar-day', 'label' => 'Upcoming', 'route' => 'events.index'],
                    ['key' => 'past', 'icon' => 'fas fa-clock-rotate-left', 'label' => 'Past', 'route' => 'events.index', 'params' => ['when' => 'past']],
                ],
            ],
            [
                'key' => 'manage',
                'icon' => 'fas fa-calendar-plus',
                'label' => 'Manage events',
                'permission' => self::MANAGE_PERMISSION,
                // The generic table: rows from the event module (limited to the organisations managed).
                'table_schema' => [
                    'slug' => 'event-manage-table',
                    'name' => 'Events',
                    'description' => 'Events of the organisations you manage',
                    'schema' => [
                        'entity' => 'events',
                        'history' => true,
                        'data_url' => '/events/manage/data',
                        'create' => ['form' => 'event-details', 'label' => 'New event'],
                        'row_component' => EventTables::EVENT_ROW,
                        'record' => self::EVENT_RECORD,
                        'dt-options' => [
                            'columns' => [
                                ['data' => 'title', 'title' => 'Event', 'visible' => true, 'link' => true, 'form-schema-uid' => 'event-details'],
                                ['data' => 'when', 'title' => 'When', 'visible' => true],
                                ['data' => 'organisation', 'title' => 'Organisation', 'visible' => true],
                                ['data' => 'status_label', 'title' => 'Status', 'visible' => true],
                                ['data' => 'registered', 'title' => 'Registered', 'visible' => true],
                            ],
                            'options' => ['pageLength' => 25, 'order' => [], 'responsive' => true],
                        ],
                        'default_view_mode' => 'inbox',
                    ],
                ],
            ],
            [
                // Venue and seating: saved venues with their zones and seats.
                'key' => 'venues',
                'icon' => 'fas fa-building',
                'label' => 'Venues',
                'route' => 'events.manage.venues',
                'permission' => self::MANAGE_PERMISSION,
            ],
        ],
    ];

    /**
     * Its tables as entities (foundation's EntityDefinitions): whose record it is, which fields are
     * personal (masked in logs, in the person's export), what it belongs to. Changed only by this
     * module's own code: the generic entity API may only read them (platform admins).
     */
    protected array $entities = [
        'events' => ['table_name' => 'events', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false, 'meta_fields' => [
            'reminded_at' => ['meta_key' => 'reminded_at', 'type' => 'datetime', 'label' => 'Reminder sent', 'required' => false, 'nullable' => true],
            'messaged_at' => ['meta_key' => 'messaged_at', 'type' => 'datetime', 'label' => 'Last message of an organiser', 'required' => false, 'nullable' => true],
        ]],
        'event_registrations' => ['table_name' => 'event_registrations', 'fields' => [], 'person' => 'user_id', 'personal' => ['name', 'email', 'phone', 'gender', 'note', 'cancel_reason'], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_registration_people' => ['table_name' => 'event_registration_people', 'fields' => [], 'personal' => ['name', 'email', 'phone', 'gender', 'age_group', 'relation'], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        'event_registration_days' => ['table_name' => 'event_registration_days', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        'event_registration_meals' => ['table_name' => 'event_registration_meals', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        // No "person": it belongs to the registration; user_id is who made the change, perhaps an organiser.
        'event_registration_edits' => ['table_name' => 'event_registration_edits', 'fields' => [], 'personal' => ['by_name', 'what_changed'], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        'event_tickets' => ['table_name' => 'event_tickets', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_days' => ['table_name' => 'event_days', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_day_checkins' => ['table_name' => 'event_day_checkins', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        'event_person_checkins' => ['table_name' => 'event_person_checkins', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false, 'lists' => ['status' => EventPersonCheckIn::STATUS_LIST]],
        'event_places' => ['table_name' => 'event_places', 'fields' => [], 'personal' => ['person'], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_rooms' => ['table_name' => 'event_rooms', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_agenda_sessions' => ['table_name' => 'event_agenda_sessions', 'fields' => [], 'personal' => ['title', 'speakers'], 'parent' => ['events', 'event_id'], 'api_writes' => false, 'lists' => ['status' => EventAgendaSession::STATUS_LIST], 'meta_fields' => [
            'planned_starts_at' => ['meta_key' => 'planned_starts_at', 'type' => 'datetime', 'label' => 'Planned start', 'required' => false, 'nullable' => true],
            'planned_ends_at' => ['meta_key' => 'planned_ends_at', 'type' => 'datetime', 'label' => 'Planned end', 'required' => false, 'nullable' => true],
            'started_at' => ['meta_key' => 'started_at', 'type' => 'datetime', 'label' => 'Started', 'required' => false, 'nullable' => true],
            'ended_at' => ['meta_key' => 'ended_at', 'type' => 'datetime', 'label' => 'Ended', 'required' => false, 'nullable' => true],
        ]],
        'event_agenda_changes' => ['table_name' => 'event_agenda_changes', 'fields' => [], 'parent' => ['event_days', 'day_id'], 'api_writes' => false, 'lists' => ['action' => EventAgendaChange::ACTION_LIST, 'status' => EventAgendaChange::STATUS_LIST], 'meta_fields' => [
            'later' => ['meta_key' => 'later', 'type' => 'string', 'label' => 'The later sessions', 'required' => false, 'nullable' => true],
        ]],
        'event_agenda_change_sessions' => ['table_name' => 'event_agenda_change_sessions', 'fields' => [], 'parent' => ['event_agenda_changes', 'change_id'], 'api_writes' => false, 'lists' => ['before_status' => EventAgendaSession::STATUS_LIST, 'after_status' => EventAgendaSession::STATUS_LIST], 'meta_fields' => [
            'before_room_id' => ['meta_key' => 'before_room_id', 'type' => 'integer', 'label' => 'Room before', 'required' => false, 'nullable' => true],
            'after_room_id' => ['meta_key' => 'after_room_id', 'type' => 'integer', 'label' => 'Room after', 'required' => false, 'nullable' => true],
            'before_planned_starts_at' => ['meta_key' => 'before_planned_starts_at', 'type' => 'datetime', 'label' => 'Planned start before', 'required' => false, 'nullable' => true],
            'before_planned_ends_at' => ['meta_key' => 'before_planned_ends_at', 'type' => 'datetime', 'label' => 'Planned end before', 'required' => false, 'nullable' => true],
            'before_started_at' => ['meta_key' => 'before_started_at', 'type' => 'datetime', 'label' => 'Started before', 'required' => false, 'nullable' => true],
            'before_ended_at' => ['meta_key' => 'before_ended_at', 'type' => 'datetime', 'label' => 'Ended before', 'required' => false, 'nullable' => true],
        ]],
        'event_agenda_session_reservations' => ['table_name' => 'event_agenda_session_reservations', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false],
        'event_crew_members' => ['table_name' => 'event_crew_members', 'fields' => [], 'person' => 'user_id', 'parent' => ['events', 'event_id'], 'api_writes' => false, 'lists' => ['status' => EventCrewMember::STATUS_LIST], 'meta_fields' => [
            EventCrewRules::BY_MOBILE => ['meta_key' => EventCrewRules::BY_MOBILE, 'type' => 'boolean', 'label' => 'Added by mobile', 'required' => false, 'nullable' => true],
        ]],
        'event_crew_duties' => ['table_name' => 'event_crew_duties', 'fields' => [], 'parent' => ['event_crew_members', 'crew_member_id'], 'api_writes' => false, 'lists' => ['duty' => EventCrew::DUTY_LIST, 'status' => EventCrewMember::STATUS_LIST]],
        'event_meal_servings' => ['table_name' => 'event_meal_servings', 'fields' => [], 'parent' => ['event_registrations', 'registration_id'], 'api_writes' => false, 'lists' => ['status' => EventMealServing::STATUS_LIST]],
        'event_meal_serving_items' => ['table_name' => 'event_meal_serving_items', 'fields' => [], 'parent' => ['event_meal_servings', 'meal_serving_id'], 'api_writes' => false, 'lists' => ['status' => EventMealServing::STATUS_LIST]],
        'event_screen_slides' => ['table_name' => 'event_screen_slides', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_feedback_forms' => ['table_name' => 'event_feedback_forms', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false, 'lists' => ['status' => EventFeedbackForm::STATUS_LIST]],
        'event_feedback_questions' => ['table_name' => 'event_feedback_questions', 'fields' => [], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_feedback_responses' => ['table_name' => 'event_feedback_responses', 'fields' => [], 'person' => 'user_id', 'personal' => ['email', 'phone', EventFeedbackResponse::NAME, EventFeedbackResponse::IP_ADDRESS, EventFeedbackResponse::USER_AGENT], 'parent' => ['events', 'event_id'], 'api_writes' => false, 'meta_fields' => [
            EventFeedbackResponse::NAME => ['meta_key' => EventFeedbackResponse::NAME, 'type' => 'string', 'label' => 'Name', 'required' => false, 'nullable' => true],
            EventFeedbackResponse::CONSENT_AT => ['meta_key' => EventFeedbackResponse::CONSENT_AT, 'type' => 'datetime', 'label' => 'Agreed that the details are saved', 'required' => false, 'nullable' => true],
            EventFeedbackResponse::IP_ADDRESS => ['meta_key' => EventFeedbackResponse::IP_ADDRESS, 'type' => 'string', 'label' => 'IP address', 'required' => false, 'nullable' => true],
            EventFeedbackResponse::USER_AGENT => ['meta_key' => EventFeedbackResponse::USER_AGENT, 'type' => 'string', 'label' => 'Browser', 'required' => false, 'nullable' => true],
            EventFeedbackResponse::KEY_HASH => ['meta_key' => EventFeedbackResponse::KEY_HASH, 'type' => 'string', 'label' => 'Key (hash), until it is finished', 'required' => false, 'nullable' => true],
        ]],
        'event_feedback_answers' => ['table_name' => 'event_feedback_answers', 'fields' => [], 'personal' => ['text'], 'parent' => ['event_feedback_responses', 'event_feedback_response_id'], 'api_writes' => false],
        'event_booking_visits' => ['table_name' => 'event_booking_visits', 'fields' => [], 'person' => 'user_id', 'personal' => ['ip_address', 'user_agent'], 'parent' => ['events', 'event_id'], 'api_writes' => false],
        'event_venues' => ['table_name' => 'event_venues', 'fields' => [], 'parent' => ['organisations', 'organisation_id'], 'api_writes' => false],
        'event_venue_zones' => ['table_name' => 'event_venue_zones', 'fields' => [], 'parent' => ['event_venues', 'venue_id'], 'api_writes' => false],
        'event_venue_stages' => ['table_name' => 'event_venue_stages', 'fields' => [], 'parent' => ['event_venues', 'venue_id'], 'api_writes' => false],
    ];

    protected array $permissions = [
        self::MANAGE_PERMISSION,
        self::USE_PERMISSION,
    ];

    protected function seedCustom(): void
    {
        $roles = collect(self::MODULE_ROLES)->mapWithKeys(fn (string $name) => [$name => Role::findOrCreate($name, 'web')]);

        $roles['admin']->givePermissionTo([self::MANAGE_PERMISSION, self::USE_PERMISSION]);
        $roles['user']->givePermissionTo(self::USE_PERMISSION);
        $roles['member']->givePermissionTo(self::USE_PERMISSION);

        Module::where('name', $this->moduleName)->first()?->assignRoles($roles->pluck('id')->all());

        // Master data: a guest's relation (what an admin changed stays).
        MasterList::seed(EventRegistration::RELATION_LIST, EventRegistration::MEAL_LIST);
        // The agenda's statuses, and how it is saved.
        MasterList::seed(EventAgendaSession::STATUS_LIST, EventAgendaChange::ACTION_LIST, EventAgendaChange::STATUS_LIST);
        // The crew's duties, and the statuses of check-ins and of the food counter.
        MasterList::seed(EventCrew::DUTY_LIST, EventCrewMember::STATUS_LIST, EventPersonCheckIn::STATUS_LIST, EventMealServing::STATUS_LIST);
        MasterList::seed(EventFeedbackForm::STATUS_LIST);
        $this->syncBusinessEntities();
        // The module's form schemas (rebuilt on every seed).
        EventForms::syncAll();
        $this->updateManageTable();
        // The Attendees list (generic table).
        EventTables::ensureAttendees();
        // Venues, and the screen's feedback wall (generic tables).
        EventTables::ensureVenues();
        EventTables::ensureWall();
        // Schedule: an event's days, rooms and sessions.
        EventTables::ensureDays();
        EventTables::ensureRooms();
        EventTables::ensureSessions();
        // The crew, and their own attendee list.
        EventTables::ensureCrew();
        EventTables::ensureCrewAttendees();
        // An event's feedback forms, and the feedback given on one.
        EventTables::ensureFeedbackForms();
        EventTables::ensureFeedbackResponses();
    }

    /** The business entities the agenda, the crew and check-ins are saved through (database/business-entities). */
    private function syncBusinessEntities(): void
    {
        foreach (glob(__DIR__.'/../business-entities/*.json') as $file) {
            app(BusinessEntityService::class)->upsertFromFile(json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /** The Manage events list of a database set up earlier: its record sections as they are now. */
    private function updateManageTable(): void
    {
        $row = DB::table('table_schemas')->where('slug', EventManageController::TABLE)->first(['id', 'schema']);
        $schema = $row ? json_decode((string) $row->schema, true) : null;
        if (is_array($schema) && ($schema['record'] ?? null) != self::EVENT_RECORD) {
            $schema['record'] = self::EVENT_RECORD;
            DB::table('table_schemas')->where('id', $row->id)->update(['schema' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'updated_at' => now()]);
        }
        // Its row component (an admin's own stays).
        TableComponents::give(EventManageController::TABLE, EventTables::EVENT_ROW);
    }
}
