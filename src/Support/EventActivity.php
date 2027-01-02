<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What this module writes in the activity log (foundation ActivityLog): its actions with their
 * words, and the entries that need some work (an event saved, a registration changed). Always
 * with the event's organisation. Only uids, counts, statuses, amounts and field names: never a
 * name, an email, a mobile, a note or an answer of a person.
 */
final class EventActivity
{
    use Loggable;

    public const ACTIONS = [
        'event_created' => 'Created an event',
        'event_changed' => 'Changed an event',
        'event_published' => 'Published an event',
        'event_cancelled' => 'Cancelled an event',
        'event_deleted' => 'Deleted an event',
        'reminder_sent' => 'Sent the reminder of an event to everyone registered',
        'message_sent' => 'Sent a message to the people registered for an event',
        'registered' => 'Registered for an event',
        'registration_changed' => 'Changed a registration',
        'registration_cancelled' => 'Cancelled a registration',
        'registration_unlocked' => 'Let a registration be changed again before paying',
        'checked_in' => 'Checked in a registration',
        'check_in_undone' => 'Undid a check-in',
        'list_downloaded' => 'Downloaded a list',
        'day_changed' => 'Changed a day of an event',
        'room_created' => 'Added a room to an event',
        'room_changed' => 'Changed a room of an event',
        'room_deleted' => 'Deleted a room of an event',
        'agenda_session_created' => 'Added a session to an event',
        'agenda_session_changed' => 'Changed a session of an event',
        'agenda_session_deleted' => 'Deleted a session of an event',
        'agenda_changed' => 'Changed the agenda on the day',
        'venue_created' => 'Added a venue',
        'venue_changed' => 'Changed a venue',
        'layout_changed' => 'Changed the seating layout of a venue',
        'seat_blocked' => 'Blocked a seat of a venue',
        'seat_freed' => 'Freed a blocked seat of a venue',
        'code_created' => 'Made a free pass or discount code',
        'code_changed' => 'Changed a free pass or discount code',
        'crew_added' => 'Added someone to the crew of an event',
        'crew_changed' => 'Changed the duties of someone in the crew',
        'crew_removed' => 'Removed someone from the crew of an event',
        'feedback_form_created' => 'Added a feedback form to an event',
        'feedback_form_changed' => 'Changed a feedback form of an event',
        'feedback_questions_changed' => 'Changed the questions of a feedback form',
        'feedback_response_removed' => 'Removed a feedback someone gave',
        'food_scanned' => 'Scanned a pass for food',
        'food_given' => 'Gave food at an event',
        'food_undone' => 'Undid food given at an event',
    ];

    /** Who cancelled a registration (the detail "cancelled_by"). */
    public const BY_PERSON = 'The person registered';

    public const BY_ORGANISER = 'An organiser';

    public const BY_TIME = 'The system: not paid in time';

    public const BY_ORDER = 'With its order';

    public const BY_DELETION = 'Their account was deleted';

    /** The event's columns shown with their old and new value; any other changed column by its name only. */
    private const EVENT_FIELDS = [
        'organisation_id', 'title', 'type', 'status', 'visibility', 'starts_at', 'ends_at', 'registration_opens_at', 'registration_closes_at', 'registration_open',
        'location_type', 'venue', 'city', 'venue_id', 'venue_arrangement', 'capacity', 'is_paid', 'child_age', 'ask_donation',
        'with_membership', 'meal_mode', 'meal_price', 'meal_required', 'feedback_enabled', 'feedback_anonymous', 'ask_days',
        'booking_mode', 'booking_label', 'booking_price_text',
    ];

    /** Columns that change with every save. */
    private const NOT_A_CHANGE = ['created_at', 'updated_at', 'created_by', 'updated_by', 'times_utc'];

    public static function register(): void
    {
        ActivityLog::actions('event', self::ACTIONS);

        Event::deleted(function (Event $event) {
            ActivityLog::record('event.event_deleted', $event, ['status' => $event->status]);
            static::logInfo('Event deleted', ['event' => $event->uid, 'by' => auth()->id()]);
        });
    }

    public static function eventCreated(Event $event, int $by): void
    {
        ActivityLog::record('event.event_created', $event, [
            'title' => $event->title,
            'status' => $event->status,
            'visibility' => $event->visibility,
            'starts_at' => $event->starts_at,
            'capacity' => $event->capacity,
            'tickets' => self::tickets($event) ?: null,
        ], null, $by);
    }

    /**
     * An event saved: one entry with everything that changed, prices included; "published" or
     * "cancelled" when that is what happened to its status. Nothing changed: no entry.
     *
     * @param  Event  $old  a clone from before the save
     * @param  array<int, string>  $columns  the columns the save changed
     */
    public static function eventChanged(Event $event, Event $old, array $columns, int $by): void
    {
        $columns = array_values(array_diff($columns, self::NOT_A_CHANGE));
        $changes = $others = [];
        foreach ($columns as $column) {
            if (in_array($column, self::EVENT_FIELDS, true) || str_starts_with($column, 'feature_')) {
                $changes[$column] = [$old->getAttribute($column), $event->getAttribute($column)];
            } else {
                $others[] = $column;
            }
        }
        // The booking link by its website: the link itself may hold a mobile (https://wa.me/…).
        if ($old->bookingHost() !== $event->bookingHost()) {
            $changes['booking_site'] = [$old->bookingHost(), $event->bookingHost()];
        }
        // Its tickets, when they were read before the save (the event form; other saves don't touch them).
        if ($old->relationLoaded('tickets') && ($before = self::tickets($old)) !== ($after = self::tickets($event, true))) {
            $changes['tickets'] = [$before, $after];
        }
        $status = in_array('status', $columns, true) ? $event->status : null;
        $action = match ($status) {
            Event::STATUS_PUBLISHED => 'event_published',
            Event::STATUS_CANCELLED => 'event_cancelled',
            default => 'event_changed',
        };
        self::changed('event.'.$action, $event, $changes, ['also_changed' => $others ?: null], (int) $event->organisation_id, $by);
    }

    /** @return array<int, string> the event's tickets with their prices: "Standard: 600, early 500, at most 100" */
    private static function tickets(Event $event, bool $fresh = false): array
    {
        $amount = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');

        return array_map(fn (array $t) => $t['name'].': '.$amount($t['price'])
            .($t['early'] ? ', early '.$amount($t['early']['price']) : '')
            .($t['limit'] !== null ? ', at most '.$t['limit'] : ''), EventProducts::ticketRows($event, $fresh));
    }

    /** A registration made, free or paid; $byOrganiser: added from the back office. */
    public static function registered(EventRegistration $registration, Event $event, ?int $by, ?float $amount = null, bool $byOrganiser = false): void
    {
        ActivityLog::record('event.registered', $registration, [
            'event' => $event->uid,
            'people' => 1 + (int) $registration->guests,
            'status' => $registration->status,
            'amount' => $amount,
            'added_by' => $byOrganiser ? self::BY_ORGANISER : null,
        ], (int) $event->organisation_id, $by);
    }

    /** A registration cancelled. Not paid in time: the entry's person is the system, whoever's page view noticed it. */
    public static function cancelled(EventRegistration $registration, ?Event $event, string $cancelledBy, ?int $by = null): void
    {
        // Not paid in time: the system's, also when the page view of someone signed in found it.
        ActivityLog::record('event.registration_cancelled', $registration, [
            'event' => $event?->uid,
            'people' => 1 + (int) $registration->guests,
            'cancelled_by' => $cancelledBy,
        ], $event ? (int) $event->organisation_id : null, $cancelledBy === self::BY_TIME ? Author::SYSTEM : $by);
    }

    /**
     * What changed in a registration: how many people, the total, the days; and which details of
     * the people, by name of the field only.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     * @param  array<int, string>  $fields  personFields()
     */
    public static function registrationChanged(EventRegistration $registration, Event $event, array $changes, array $fields, ?int $by, bool $byOrganiser = false): void
    {
        self::changed('event.registration_changed', $registration, $changes, [
            'details_changed' => $fields ?: null,
            'event' => $event->uid,
            'changed_by' => $byOrganiser ? self::BY_ORGANISER : null,
        ], (int) $event->organisation_id, $by, $fields !== []);
    }

    /** @return array<int, string> the details that differ between two lists of a registration's people, in words */
    public static function personFields(array $before, array $after): array
    {
        $fields = ['name' => 'name', 'relation' => 'relation', 'phone' => 'mobile', 'gender' => 'gender', 'meal' => 'meal', 'email' => 'email',
            'attend_mode' => 'attending', 'age_group' => 'adult or child', 'ticket' => 'ticket', 'seat' => 'seat', 'member_details' => 'member details'];
        $changed = [];
        foreach (array_intersect_key($after, $before) as $i => $person) {
            foreach ($fields as $key => $label) {
                if (($before[$i][$key] ?? null) != ($person[$key] ?? null)) {
                    $changed[$label] = true;
                }
            }
        }

        return array_keys($changed);
    }

    /**
     * An entry with old and new values; also when only something without a value to show changed
     * ($anyway, or "also_changed" in the details). Nothing changed: no entry.
     */
    public static function changed(string $action, $record, array $changes, array $details, ?int $organisationId, ?int $by, bool $anyway = false): void
    {
        if ($changes !== []) {
            ActivityLog::recordChange($action, $record, $changes, $details, $organisationId, $by);
        } elseif ($anyway || ! empty($details['also_changed'])) {
            ActivityLog::record($action, $record, $details, $organisationId, $by);
        }
    }

    /**
     * The same details for a save through foundation (RecordHistory::say()): its fields must hold
     * nothing about a person. Nothing changed: [].
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes  field => [old, new]
     * @param  list<string>  $others  fields that changed too, without their values
     */
    public static function changes(array $changes, array $others = []): array
    {
        $details = [];
        foreach ($changes as $field => [$old, $new]) {
            $details["old.{$field}"] = $old;
            $details["new.{$field}"] = $new;
        }

        return $details + ($others !== [] ? ['also_changed' => $others] : []);
    }
}
