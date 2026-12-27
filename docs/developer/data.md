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
| The screen | `events.screen_message`, `screen_wall`, `screen_approve`, `screen_rating`, `screen_qr`, `screen_seconds`, `screen_theme` (`EventScreens`) |
| The screen's slides | `event_screen_slides` (title, text, sort) |
| Booked on another website | `events.booking_mode` (`own`, `external`), `booking_url`, `booking_label`, `booking_price_text` (`BookingLink`) |
| Its page views and clicks | `event_booking_visits`: one row each, `kind` `view` or `forward`, with the place, device and booking site then; `visitor` is a code of that day. A click also has `user_id` (signed in) or `ip_address` and `user_agent` (a guest); a view has none of the three (`BookingVisits`). Personal data: in *Download my data*, and never shown to an organisation's admins |
| Tickets | `event_tickets`: one row a ticket, with its commerce product (`product_id`), price, limit, who it is for, early-bird price and end (UTC), zone (`EventProducts::ticketRows()`) |

## Registrations

| What | Where |
| --- | --- |
| The registration (status, order, counts, meals counted) | `event_registrations` |
| Each person (registrant and guests) | `event_registration_people`: position, role, name, email, phone, gender, meal, how they attend, adult or child, relation, member, ticket, seat, gate… |
| What another module adds to a person (e.g. community's school details) | `event_registration_person_metas`, keys with dots for nested values (`member_details.summary`) |
| The days they come | `event_registration_days` (none: every day) |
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
