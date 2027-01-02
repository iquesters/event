# Where an event's data is kept

The team's rule for entity tables: **only normal columns, no JSON column**. A field the module
knows is a column; a list gets its own table; what an admin, an organiser or another module adds
goes in a metas table (key and value).

## Events

| What | Where |
| --- | --- |
| The event (title, times in UTC, venue, status…) | `events` |
| Child age, *ask for a donation*, *registering is joining* | `events.child_age`, `ask_donation`, `with_membership` (`Event::paid($key)`) |
| Food | `events.meal_mode` (off, included, paid), `meal_price`, `meal_required`, `meal_product_id` (`EventMeals`) |
| Feature packs | `events.feature_schedule`, `feature_venue`, `feature_sponsors`, `feature_on_site`, `feature_screens`, `feature_engagement`, `feature_online`, `feature_merchandise`, `feature_stay` (`EventFeatures`) |
| The screen | `events.screen_message`, `screen_wall`, `screen_approve`, `screen_rating`, `screen_qr`, `screen_seconds`, `screen_theme` (`EventScreens`). Its look: `screen/show`; an app's own colours, background, QR code and faces go into an override of `screen/look` |
| The screen's slides | `event_screen_slides` (title, text, sort) |
| Booked on another website | `events.booking_mode` (`own`, `external`), `booking_url`, `booking_label`, `booking_price_text` (`BookingLink`) |
| Its page views and clicks | `event_booking_visits`: one row each, `kind` `view` or `forward`, with the place, device and booking site then; `visitor` is a code of that day. A click also has `user_id` (signed in) or `ip_address` and `user_agent` (a guest); a view has none of the three (`BookingVisits`). Personal data: in *Download my data*, and never shown to an organisation's admins |
| When its reminder went out | `event_metas`, key `reminded_at` (UTC; `Event::META_REMINDED_AT`). Its `status` is a master data id (`entity_status`) |
| When an organiser last wrote to the people registered | `event_metas`, key `messaged_at` (UTC; `Event::META_MESSAGED_AT`), not for a test. The text isn't kept here |
| The agenda: days, rooms, sessions | `event_days`, `event_rooms`, `event_agenda_sessions` (`EventSchedule`). A session's `starts_at` and `ends_at` are the time expected now; `status` what was pressed for it (empty: planned); `is_fixed` keeps its time when others move |
| What only some sessions have | `event_agenda_session_metas`: `planned_starts_at`, `planned_ends_at` (the time before it was changed on the day), `started_at`, `ended_at` (when it really was). UTC, as text; `EventAgendaSession` gives them as times |
| How the day was run | `event_agenda_changes`: one row a press (day, room, session, `action`, `status` done or undone, who). `event_agenda_change_sessions`: one row for each session it changed, before and after. What only some have is in their metas: `later`; the room, the plan and the real times before |
| The agenda screen's link | `events.agenda_key` |
| Tickets | `event_tickets`: one row a ticket, with its commerce product (`product_id`), price, limit, who it is for, early-bird price and end (UTC), zone (`EventProducts::ticketRows()`) |

Another module can have its own screen for the hall at `/screen/{key}/…`: `EventScreens::key()` and `byKey()` give the key (`events.screen_key`) and its event, `event::screen.base` and `event::screen.tools` the shared style and script.
It adds its page to one of the event's menus in its service provider, with `EventMenus::add($menu, $key, $entry)`; `$entry` gets the event and gives `label`, `url` and `icon`, or null when it isn't for this event.

## Registrations

| What | Where |
| --- | --- |
| The registration (status, order, counts, meals counted) | `event_registrations` |
| Each person (registrant and guests) | `event_registration_people`: position, role, name, email, phone, gender, meal, how they attend, adult or child, relation, member, ticket, seat, gate… |
| What another module adds to a person (e.g. community's school details) | `event_registration_person_metas`, keys with dots for nested values (`member_details.summary`) |
| The days they come | `event_registration_days` (none: every day) |
| Its 6-character code | `event_registrations.short_code`, unique within the event; `TicketCode` makes and finds it |
| Changes after registering | `event_registration_edits`: who, when, by an admin or not, one change a line in `what_changed` |

Read and write them through the registration, never the tables directly:

```php
$registration->peopleList();          // every person as an array, metas included
$registration->savePeople($people);   // replaces them (rows and metas) in one transaction
$registration->dayIds();              // null = every day
$registration->saveDays([3, 4]);
$registration->recordEdit(['Guest 1 meal: Veg → Non-veg'], $userId, $name, admin: true);
$registration->edits;                 // newest last; ->lines() gives the changes
```

## Crew and food

| What | Where |
| --- | --- |
| Someone in an event's crew | `event_crew_members`: the event and their account, no name or address of its own |
| What they do there | `event_crew_duties`, one row for each duty |
| Who came | `event_person_checkins`: a row for each person of a pass (`person`: their `position` in `event_registration_people`) at a day's entrance, a session's door or the event; when, by whom, perhaps undone. `event_registrations.checked_in_at`: when the first of them came. Not used any more: `event_day_checkins`, `event_agenda_session_reservations.checked_in_at` |
| A scan at the food counter | `event_meal_servings`: when, by whom |
| The food given | `event_meal_serving_items`: a row for each person's meal, the kind, when, by whom, perhaps undone (`person` empty: a free registration doesn't say who eats what) |

Each has its meta table (`…_metas`). A crew member's has `added_by_mobile` when the admin typed a mobile number: the list then shows the mobile's last digits, not the account's email. The others are empty for now. A removed crew member's row is really deleted, so they can be added again.
Booked meals stay in `event_registration_meals`; `MealCounter` says what is left: booked less given, never more than the pass's
meals in all, also when someone changed the kind after eating.

## Venues

| What | Where |
| --- | --- |
| A venue, its zones and seats | `event_venues`, `event_venue_zones` |
| The stage of each arrangement | `event_venue_stages` (arrangement, x, y, width, angle, shape, label) |

## Who did what

What happens to events and registrations is in foundation's activity log (`activities`,
`activity_metas`), always with the event's organisation. The actions and their words are
`EventActivity::ACTIONS`; the ones that need some work (an event saved, a registration changed)
have a method there. A new action: add its words, then one line where it happens, after it worked:

```php
ActivityLog::record('event.checked_in', $registration, ['event' => $event->uid], (int) $event->organisation_id);
```

Never a person's name, email, mobile, gender, note or answer: only uids, counts, statuses,
amounts and names of fields. A session's title, speakers and description may name people, so only
that they changed is kept; of a code, its uid and what it gives.

### The agenda on the day

A press isn't written here in the request: `RecordHistoryJob` (foundation, the normal queue) writes
one entry, *Changed the agenda on the day* (what was pressed, the session's uid, minutes), and the rows of
`event_agenda_changes`, a moment after the answer. Undo reads those rows, so it needs the queue worker.

## Lists from master data

A guest's relation (`relation`) and a person's gender (foundation's `gender`, without *Prefer not
to say*) are master data (foundation `MasterList`): forms name the list (`optionsFrom`) and get
the choices when they are served; the server checks answers against the same list.

```php
EventRegistration::relations();          // key => label, in the admin's order
EventRegistration::relationLabel('spouse');
EventRegistration::genderOptions();      // for a form field: ['optionsFrom' => …]
```

The apps' forms go through `EventForms::served()`, which fills the options in. The kinds of
meal are the list `meal` (`EventMeals::kinds()`, `EventRegistration::mealLabel()`); a registration's
counts are rows of `event_registration_meals` (`$registration->meals()`, `saveMeals()`).

The agenda's statuses are master data too, and those columns hold the **id** of the row, not the word:
`event_agenda_session_status` (planned, live, ended, cancelled), `event_agenda_action` and
`event_agenda_change_status`. So are the crew's: `event_crew_status` (only active), `event_crew_duty`, `event_checkin_status` and `event_meal_serving_status`
(scanned, given, undone). The models turn the id into the word and back (foundation `MasterStatus`); in a query
use `MasterList::id('event_agenda_session_status', 'live')`. The code works with the keys, so an admin can change only the names.

## Saving the agenda

The sessions are saved through three business entities (`database/business-entities`, written by the module's seeder):

| Business entity | Saves | Used by |
| --- | --- | --- |
| `event-agenda` | An event's rooms and sessions with their metas; only the rows that are sent | The event form's Agenda step (`EventSchedule::saveAgenda()`) and *Run the agenda* (`AgendaRun`) |
| `event-agenda-session` | One session with its metas; the reservations go when it has no limit any more | *Days and sessions*: change or delete a session (`AgendaSessionRules`) |
| `event-agenda-change` | A press and the sessions it changed | Only the queued job |

The rest of *Days and sessions* changes one table each and goes through the entity API (api.md).

`AgendaTimes` works out what a change of time does to the later sessions in the room; it doesn't touch the database.
When the whole event moves to another date, its days and sessions move by the same number of days (`EventSchedule::moveWith()`), unless one was started.

## Feedback

| Table | What | Saved by |
|---|---|---|
| `event_feedback_forms` | An event's feedback forms: title, open or closed (master data `event_feedback_form_status`) | Business entity `event-feedback-form` (`FeedbackFormRules`) |
| `event_feedback_questions` | A form's questions (`event_id` too, for the version before). `description`: shown under the question. `rating_style`: how a rating looks, `stars`, `emoji`, `numbers` or `words` (`RatingStyle`); the answer is 1 to 5 in each | The questions page; a new form's with the form |
| `event_feedback_responses` | One time someone answered: `user_id` signed in, else `email`, `phone` as typed (not verified) and `matched_user_id`, the account they belong to. `completed_at` empty: not finished. `wall`: the comment may go on the event's screen, `wall_name`: with the name | `Services\FeedbackFlow`; an organiser may only remove one (`FeedbackResponseRules`) |
| `event_feedback_response_metas` | `name`, `consent_at`, `ip_address`, `user_agent`, `key_hash` (until it is finished) | with the response |
| `event_feedback_answers` | An answer; all empty: skipped | `Services\FeedbackFlow` |

`FeedbackPerson` decides which name is shown to whom: `known()` for the visitor and the screen, `name()` for the organiser.

## Forms

The shared forms (event, free registration, cancel, codes, venue, screen, schedule) are saved in
`form_schemas` by `event:seed`. The forms of one event are not saved: `EventForms::live()` says how
each is built, and user-interface (`LiveForms`) builds it when it is opened, by its slug
(`event-paid-registration-{uid}`, `event-paid-change-…`, `event-add-attendee-…`,
`event-registration-edit-…`, `event-registration-admin-edit-…`, `event-registration-…`,
`event-days-…`, `event-feedback-…`). So nothing has to be rebuilt when a price, a day or a question
changes. A new form of this kind goes in `live()`; never write it to `form_schemas`.

## Upgrading from JSON

The migrations of 22 Dec 2026 convert every event, registration and venue, and `down()` puts
the JSON back. Each migration's `convert()` is public for tools that bring in another app's
data with the old columns (Shoz's `site:import-organisation`).

Trying them forward and back many times on MariaDB? It keeps dropped columns hidden until the
table is rebuilt, and after a few rounds adding a column to `events` fails with "Row size too
large". Run `OPTIMIZE TABLE events;` (it rebuilds the table) before migrating again. A single
forward run, as on a server, is not affected (the row is about 565 of the 8126 bytes allowed).
