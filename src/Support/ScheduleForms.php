<?php

namespace Iquesters\Event\Support;

/**
 * The Agenda pack's form schemas (built by EventForms::syncAll, event:seed):
 * the organisers' Days and sessions page (the setting, a day, a room, a
 * session), Run the agenda (reschedule or cancel a session, a new link for the
 * hall's screen) and the attendees' buttons (reserve a seat, cancel it, change days).
 */
final class ScheduleForms
{
    /** Admins: the agenda's setting ({uid} = the event). */
    public const SETTINGS = 'event-schedule';

    /** Admins: a day's label, hours and limit ({uid} = the day). */
    public const DAY = 'event-day';

    /** Admins: a new room ({uid} = the event), and a room ({uid} = the room). */
    public const ROOM_ADD = 'event-room-add';

    public const ROOM = 'event-room';

    /** Admins: a new session ({uid} = the event), and a session ({uid} = the session). */
    public const SESSION_ADD = 'event-agenda-session-add';

    public const SESSION = 'event-agenda-session';

    /** Run the agenda ({uid} = the event; the page fills in the session and the token): another time or room, and cancelled. */
    public const RESCHEDULE = 'event-agenda-session-reschedule';

    public const CANCEL = 'event-agenda-session-cancel';

    /** Run the agenda ({uid} = the event): a new link for the hall's screen; the old one stops. */
    public const NEW_LINK = 'event-agenda-link';

    /** Where Run the agenda saves (AgendaRun). */
    private const AGENDA_ENDPOINT = '/api/foundation/v1/business-entity/update/event-agenda/{uid}';

    /** What of the event itself the agenda's pages save (AgendaLinkRules). */
    private const EVENT_ENDPOINT = '/api/foundation/v1/entity/update/events/{uid}';

    /** A new room or session ({uid} = the event): AgendaRoomRules, AgendaSessionAddRules. */
    private const ADD_ENDPOINT = '/api/foundation/v1/entity/store/%s?event={uid}';

    public const FIXED_HELP = 'Its time does not move when others do, e.g. lunch or a chief guest.';

    /** Attendees: reserve seats at a session ({uid} = the session): with guests (how many), or alone. */
    public const RESERVE = 'event-agenda-session-reserve';

    public const RESERVE_ONE = 'event-agenda-session-reserve-one';

    /** Attendees: give back the seats reserved ({uid} = the session). */
    public const UNRESERVE = 'event-agenda-session-unreserve';

    /** The start of the slug of one event's "Change days" form. */
    public const MY_DAYS = 'event-days-';

    /** @return array<string, array{0: string, 1: array}> slug => [name, schema] */
    public static function all(): array
    {
        return [
            self::SETTINGS => ['Event agenda', self::settings()],
            self::DAY => ['Event day', self::day()],
            self::ROOM_ADD => ['Add a room', self::room(true)],
            self::ROOM => ['Room', self::room(false)],
            self::SESSION_ADD => ['Add a session', self::session(true)],
            self::SESSION => ['Session', self::session(false)],
            self::RESCHEDULE => ['Reschedule a session', self::reschedule()],
            self::CANCEL => ['Cancel a session', self::cancel()],
            self::NEW_LINK => ['New agenda screen link', self::newLink()],
            self::RESERVE => ['Reserve seats at a session', self::reserve(true)],
            self::RESERVE_ONE => ['Reserve a seat at a session', self::reserve(false)],
            self::UNRESERVE => ['Cancel a session seat', self::unreserve()],
        ];
    }

    public static function settings(): array
    {
        return [
            'endpoint' => self::EVENT_ENDPOINT,
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => AgendaLinkRules::ASK_DAYS, 'label' => 'Ask people which days they will come', 'type' => 'checkbox',
                    'helperText' => 'The registration form asks "Which days will you come?". A day with a limit then counts only the people coming that day, and check-in shows who chose it.'],
            ],
        ];
    }

    public static function day(): array
    {
        return [
            // Saved through the entity API (AgendaDayRules).
            'entity' => 'event_days',
            'submitButtonLabel' => 'Save',
            'modes' => [
                'edit' => ['method' => 'PUT', 'allowDelete' => false],
                'view' => ['allowDelete' => false],
            ],
            'fields' => [
                ['id' => 'label', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 80, 'placeholder' => 'e.g. Day 1, Opening day'],
                ['id' => 'starts_at', 'label' => 'Opens', 'type' => 'datetime-local', 'helperText' => 'Empty: at the event\'s start time.'],
                ['id' => 'ends_at', 'label' => 'Closes', 'type' => 'datetime-local', 'helperText' => 'Empty: at the event\'s end time.'],
                ['id' => 'capacity', 'label' => 'Most people that day', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit',
                    'helperText' => 'Counts the people coming that day, when the form asks which days they come.'],
            ],
        ];
    }

    public static function room(bool $new): array
    {
        return [
            'submitButtonLabel' => $new ? 'Add the room' : 'Save',
            // Saved and deleted through the entity API (AgendaRoomRules).
            ...($new ? ['endpoint' => sprintf(self::ADD_ENDPOINT, 'event_rooms'), 'method' => 'POST', 'allowCancel' => false] : ['entity' => 'event_rooms']),
            'modes' => $new
                ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]]
                // Deleting a room keeps its sessions (they have no room then).
                : ['edit' => ['method' => 'PUT'], 'view' => ['allowDelete' => true]],
            'defaultFieldSize' => 'auto',
            'fields' => [
                ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 80, 'placeholder' => 'e.g. Main hall'],
                ['id' => 'capacity', 'label' => 'Seats', 'type' => 'number', 'min' => 1, 'placeholder' => 'Optional'],
                ['id' => 'note', 'label' => 'Where it is', 'type' => 'text', 'maxLength' => 255, 'placeholder' => 'e.g. First floor, left of the stage'],
            ],
        ];
    }

    public static function session(bool $new): array
    {
        return [
            'submitButtonLabel' => $new ? 'Add the session' : 'Save',
            // Every opening reads the session again: a row of the list has no agenda_token and may be old.
            // Saved and deleted through a business entity (AgendaSessionRules).
            ...($new
                ? ['endpoint' => sprintf(self::ADD_ENDPOINT, 'event_agenda_sessions'), 'method' => 'POST', 'allowCancel' => false]
                : ['entity' => 'business-entity/'.AgendaSessionRules::SESSION, 'dataEndpoint' => '/events/manage/sessions/{uid}']),
            'modes' => $new
                ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]]
                // Refused for one that was started or has reserved seats.
                : ['edit' => ['method' => 'PUT'], 'view' => ['allowDelete' => true]],
            'fields' => [
                // The agenda as it was when the form was opened: changed meanwhile, the save is refused.
                ...($new ? [] : [['id' => 'agenda_token', 'type' => 'hidden']]),
                ['id' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. Keynote: the next ten years'],
                ['id' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime-local', 'required' => true, 'helperText' => 'Its day is worked out from this.'],
                ['id' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime-local'],
                ['id' => 'is_fixed', 'label' => 'Fixed time', 'type' => 'checkbox', 'helperText' => self::FIXED_HELP],
                self::roomField(),
                ['id' => 'speakers', 'label' => 'Speakers', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 2000, 'placeholder' => 'One name per line'],
                ['id' => 'description', 'label' => 'About it', 'type' => 'textarea', 'rows' => 3, 'maxLength' => 5000],
                ['id' => 'capacity', 'label' => 'Seats', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit',
                    'helperText' => 'With a limit, people with a '.EventWords::t('ticket').' reserve a seat first (free). Empty: anyone with a '.EventWords::t('ticket').' may come.'],
                ['id' => 'online_url', 'label' => 'Online link', 'type' => 'url', 'maxLength' => 500, 'placeholder' => 'https://…',
                    'helperText' => 'To join it online. Shown to people with a confirmed '.EventWords::t('ticket').' only.'],
            ],
        ];
    }

    /** The event's rooms ({uid} = the event, or a session of it). */
    private static function roomField(): array
    {
        return ['id' => 'room', 'label' => 'Room', 'type' => 'select', 'optionsFrom' => ['url' => '/events/manage/schedule/rooms/{uid}']];
    }

    public static function reschedule(): array
    {
        return self::press('reschedule', 'Reschedule', [
            ['id' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime-local', 'required' => true],
            ['id' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime-local'],
            self::roomField(),
        ]);
    }

    public static function cancel(): array
    {
        return self::press('cancel', 'Cancel the session', []);
    }

    /** A form of Run the agenda: one press, saved as its buttons are. The page shows the answer. */
    private static function press(string $action, string $button, array $fields): array
    {
        return [
            'endpoint' => self::AGENDA_ENDPOINT,
            'method' => 'PUT',
            'submitButtonLabel' => $button,
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'successRedirect' => 'none',
            'disableSnackbar' => true,
            'defaultFieldSize' => 12,
            'fields' => [
                ['id' => 'action', 'type' => 'hidden', 'default' => $action],
                ['id' => 'session', 'type' => 'hidden'],
                ['id' => 'token', 'type' => 'hidden'],
                ...$fields,
            ],
        ];
    }

    public static function newLink(): array
    {
        return [
            'endpoint' => self::EVENT_ENDPOINT,
            'method' => 'PUT',
            'submitButtonLabel' => 'Make a new link',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'successRedirect' => 'reload',
            'disableSnackbar' => true,
            'fields' => [
                ['id' => AgendaLinkRules::NEW_LINK, 'type' => 'hidden', 'default' => '1'],
            ],
        ];
    }

    public static function reserve(bool $withGuests): array
    {
        return [
            'endpoint' => '/events/sessions/{uid}/reserve',
            'method' => 'POST',
            'submitButtonLabel' => $withGuests ? 'Reserve' : 'Reserve a seat',
            'submittingLabel' => 'Reserving',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'defaultFieldSize' => 'auto',
            'fields' => $withGuests
                ? [['id' => 'seats', 'label' => 'Seats (you and your guests)', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 11]]
                : [],
        ];
    }

    public static function unreserve(): array
    {
        return [
            'endpoint' => '/events/sessions/{uid}/reserve',
            'method' => 'DELETE',
            'submitButtonLabel' => 'Cancel my seat',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'fields' => [],
        ];
    }

    /** The registrant's "Change days" of one event (its days as choices): event-days-{uid}. */
    public static function myDaysSlug(string $eventUid): string
    {
        return self::MY_DAYS.strtolower($eventUid);
    }

    public static function myDays(array $daysField): array
    {
        return [
            'endpoint' => '/events/{uid}/days',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save my days',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'fields' => [$daysField],
        ];
    }
}
