<?php

namespace Iquesters\Event\Support;

/**
 * The Schedule pack's form schemas (built by EventForms::syncAll, event:seed):
 * the organisers' Days and sessions page (the setting, a day, a room, a
 * session) and the attendees' buttons (reserve a seat, cancel it, change days).
 */
final class ScheduleForms
{
    /** Admins: the schedule's setting ({uid} = the event). */
    public const SETTINGS = 'event-schedule';

    /** Admins: a day's label, hours and limit ({uid} = the day). */
    public const DAY = 'event-day';

    /** Admins: a new room ({uid} = the event), and a room ({uid} = the room). */
    public const ROOM_ADD = 'event-room-add';

    public const ROOM = 'event-room';

    /** Admins: a new session ({uid} = the event), and a session ({uid} = the session). */
    public const SESSION_ADD = 'event-session-add';

    public const SESSION = 'event-session';

    /** Attendees: reserve seats at a session ({uid} = the session): with guests (how many), or alone. */
    public const RESERVE = 'event-session-reserve';

    public const RESERVE_ONE = 'event-session-reserve-one';

    /** Attendees: give back the seats reserved ({uid} = the session). */
    public const UNRESERVE = 'event-session-unreserve';

    /** @return array<string, array{0: string, 1: array}> slug => [name, schema] */
    /** The start of the slug of one event's "Change days" form. */
    public const MY_DAYS = 'event-days-';

    public static function all(): array
    {
        return [
            self::SETTINGS => ['Event schedule', self::settings()],
            self::DAY => ['Event day', self::day()],
            self::ROOM_ADD => ['Add a room', self::room(true)],
            self::ROOM => ['Room', self::room(false)],
            self::SESSION_ADD => ['Add a session', self::session(true)],
            self::SESSION => ['Session', self::session(false)],
            self::RESERVE => ['Reserve seats at a session', self::reserve(true)],
            self::RESERVE_ONE => ['Reserve a seat at a session', self::reserve(false)],
            self::UNRESERVE => ['Cancel a session seat', self::unreserve()],
        ];
    }

    public static function settings(): array
    {
        return [
            'endpoint' => '/events/manage/{uid}/schedule',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'ask_days', 'label' => 'Ask people which days they will come', 'type' => 'checkbox',
                    'helperText' => 'The registration form asks "Which days will you come?". A day with a limit then counts only the people coming that day, and check-in shows who chose it.'],
            ],
        ];
    }

    public static function day(): array
    {
        return [
            'submitButtonLabel' => 'Save',
            'modes' => [
                'edit' => ['endpoint' => '/events/manage/days/{uid}', 'method' => 'PUT', 'allowDelete' => false],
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
            ...($new ? ['endpoint' => '/events/manage/{uid}/rooms', 'method' => 'POST', 'allowCancel' => false, 'disableSnackbar' => true] : []),
            'modes' => $new
                ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]]
                // Deleting a room keeps its sessions (they have no room then).
                : ['edit' => ['endpoint' => '/events/manage/rooms/{uid}', 'method' => 'PUT', 'allowDelete' => true], 'view' => ['allowDelete' => false]],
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
            ...($new ? ['endpoint' => '/events/manage/{uid}/sessions', 'method' => 'POST', 'allowCancel' => false, 'disableSnackbar' => true] : []),
            'modes' => $new
                ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]]
                // Deleting a session frees the seats people reserved there.
                : ['edit' => ['endpoint' => '/events/manage/sessions/{uid}', 'method' => 'PUT', 'allowDelete' => true], 'view' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. Keynote: the next ten years'],
                ['id' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime-local', 'required' => true, 'helperText' => 'Its day is worked out from this.'],
                ['id' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime-local'],
                ['id' => 'room', 'label' => 'Room', 'type' => 'select', 'optionsFrom' => ['url' => '/events/manage/schedule/rooms/{uid}']],
                ['id' => 'speakers', 'label' => 'Speakers', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 2000, 'placeholder' => 'One name per line'],
                ['id' => 'description', 'label' => 'About it', 'type' => 'textarea', 'rows' => 3, 'maxLength' => 5000],
                ['id' => 'capacity', 'label' => 'Seats', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit',
                    'helperText' => 'With a limit, people with a '.EventWords::t('ticket').' reserve a seat first (free). Empty: anyone with a '.EventWords::t('ticket').' may come.'],
                ['id' => 'online_url', 'label' => 'Online link', 'type' => 'url', 'maxLength' => 500, 'placeholder' => 'https://…',
                    'helperText' => 'To join it online. Shown to people with a confirmed '.EventWords::t('ticket').' only.'],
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
