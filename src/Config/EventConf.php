<?php

namespace Iquesters\Event\Config;

use Iquesters\Event\Enums\Module;
use Iquesters\Foundation\Support\BaseConf;

/** Event settings, stored in the DB conf (see docs/developer/configuration.md). */
class EventConf extends BaseConf
{
    protected ?string $identifier = Module::EVENT;

    /** Event types to choose from (comma-separated). */
    protected string $event_types;

    /** Whether events can be public (a page anyone can open). */
    protected bool $public_events;

    /**
     * The attendee pages served here: /e/{uid}, /explore/events and the
     * /events pages (register, change, feedback). Off: they go to the public
     * site (foundation public_site_url) at the same path; managing stays.
     */
    protected bool $public_pages;

    /** What people get for an event, as the pages and emails call it (e.g. "pass"): one, and several. */
    protected string $ticket_word;

    protected string $ticket_word_plural;

    /**
     * The public page's word for people who paid but whose payment is still being
     * checked (not yet approved): "19 going · 7 interested".
     */
    protected string $interested_word;

    /**
     * The mobile number's label on the registration forms, the same for the
     * person registering and their guests (e.g. "Mobile" when the organisers
     * don't use WhatsApp).
     */
    protected string $mobile_label;

    /** An event must say when it ends (its end date and time), not only when it starts. */
    protected bool $require_end_time;

    /**
     * An event in person (or in person and online) must have a Google Maps link: typed, or
     * from the saved venue chosen for it.
     */
    protected bool $require_maps_link;

    /**
     * The time to book, in minutes, where places are limited (seats to choose or a places
     * limit): from the first seat chosen (or, with no seats, the details saved) until the
     * payment details are sent. Not sent by then: the registration is cancelled ("Not paid in
     * time") and its seats and places are free again. 0: no time limit, as before (seats
     * chosen are kept 10 minutes while registering, an unpaid registration keeps them).
     */
    protected int $booking_minutes;

    /**
     * How often one address may ask for the public events (lists, an event, its seats) in a
     * minute. A website that asks for all its visitors comes from one address, unless it passes
     * theirs on: keep it well above the pages opened there in a busy minute.
     */
    protected int $public_requests_per_minute;

    /**
     * How many page views of one event booked on another website are counted from one address in
     * an hour, so nobody can fill the numbers with made-up visits. Many people on one Wi-Fi or
     * mobile network share an address. More aren't counted; the page still opens.
     */
    protected int $booking_views_per_hour;

    /**
     * How many hours before an event starts its reminder is sent (the message "Reminder before the
     * event"). 0: never by itself, only with the button on the event's Attendees page.
     */
    protected int $reminder_hours;

    /** An agenda session nobody ended on the day counts as over this many hours after its expected end. */
    protected int $agenda_end_after_hours;

    /** The most people in the crew of one event. */
    protected int $crew_per_event_max;

    /** How many hours after an event ends its crew can still open their pages. */
    protected int $crew_access_hours_after;

    /** How many feedbacks may be started from one address in a minute. A whole hall may be on one Wi-Fi. */
    protected int $feedback_starts_per_minute;

    /** How often a feedback form may be opened and its pages saved from one address in a minute. */
    protected int $feedback_steps_per_minute;

    /**
     * For how many feedbacks from one address in an hour it is looked up whether the email or
     * mobile has an account (both the same one's: the name isn't asked). After that everyone is asked their name,
     * so nobody can find out who has an account.
     */
    protected int $feedback_lookups_per_hour;

    /** After how many days the IP address and browser of a feedback are deleted. 0: never. */
    protected int $feedback_visitor_days;

    /** How many questions a feedback form may have, in every organisation. */
    protected int $feedback_max_questions;

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->event_types = 'Meet-up,Reunion,Seminar,Workshop,Sports,Cultural,Fundraiser,Other';
        $default_values->public_events = true;
        $default_values->public_pages = true;
        $default_values->ticket_word = 'ticket';
        $default_values->ticket_word_plural = 'tickets';
        $default_values->interested_word = 'interested';
        $default_values->mobile_label = 'Mobile (WhatsApp)';
        // Off as before; an app turns them on (Shoz does).
        $default_values->require_end_time = false;
        $default_values->require_maps_link = false;
        // Off as before; an app sets its time (Shoz: 25 minutes).
        $default_values->booking_minutes = 0;
        $default_values->public_requests_per_minute = 1500;
        $default_values->booking_views_per_hour = 60;
        $default_values->reminder_hours = 24;
        $default_values->agenda_end_after_hours = 3;
        $default_values->crew_per_event_max = 20;
        $default_values->crew_access_hours_after = 24;
        $default_values->feedback_starts_per_minute = 120;
        $default_values->feedback_steps_per_minute = 1500;
        $default_values->feedback_lookups_per_hour = 300;
        $default_values->feedback_visitor_days = 90;
        $default_values->feedback_max_questions = 30;
    }

    protected function rules(): array
    {
        return [
            'event_types' => 'string|max:1000',
            'public_events' => 'boolean',
            'public_pages' => 'boolean',
            'ticket_word' => 'string|min:2|max:30',
            'ticket_word_plural' => 'string|min:2|max:30',
            'interested_word' => 'string|min:2|max:40',
            'mobile_label' => 'string|min:2|max:40',
            'require_end_time' => 'boolean',
            'require_maps_link' => 'boolean',
            'booking_minutes' => 'integer|min:0|max:240',
            'public_requests_per_minute' => 'integer|min:60|max:100000',
            'booking_views_per_hour' => 'integer|min:1|max:100000',
            'reminder_hours' => 'integer|min:0|max:168',
            'agenda_end_after_hours' => 'integer|min:1|max:24',
            'crew_per_event_max' => 'integer|min:1|max:1000',
            'crew_access_hours_after' => 'integer|min:0|max:720',
            'feedback_starts_per_minute' => 'integer|min:1|max:100000',
            'feedback_steps_per_minute' => 'integer|min:10|max:100000',
            'feedback_lookups_per_hour' => 'integer|min:0|max:100000',
            'feedback_visitor_days' => 'integer|min:0|max:3650',
            // At least as many as we recommend (FeedbackPresets::RECOMMENDED).
            'feedback_max_questions' => 'integer|min:7|max:100',
        ];
    }

    /** @return string[] */
    public function types(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->event_types))));
    }
}
