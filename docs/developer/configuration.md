# Settings

Event settings live in the DB conf (`EventConf`, identifier `iquesters/event`):

```php
use Iquesters\Event\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;

ConfProvider::from(Module::EVENT)->types();
```

| Setting | Default | Meaning |
|---|---|---|
| `event_types` | `Meet-up,Reunion,Seminar,Workshop,Sports,Cultural,Fundraiser,Other` | Types to choose from (comma-separated) |
| `public_events` | `true` | Whether an event can be public (a page anyone can open, `/e/{slug}`) |
| `mobile_label` | `Mobile (WhatsApp)` | The mobile number's label on the registration forms, the same for the person registering and their guests (e.g. `Mobile`) |
| `booking_minutes` | `0` | **The time to book**, in minutes (0: no limit, as before; at most 240). One clock from the first seat chosen (or, without seats, the details saved) through the payment, only where places are limited (seating or a places limit). Payment details not sent by then: the registration and its order are cancelled ("Not paid in time"), the seats and places go to others. Seats are kept while choosing for this long too (0: 10 minutes). On, people may change or cancel until they send payment details (off: until *Continue to payment*). Shoz: 25 |
| `public_requests_per_minute` | `1500` | How often one address may ask for the public events (lists, an event, its seats: `/api/event/v1/public/…`) in a minute; more get an error (429) until the minute is over. At least 60. A website that asks for all its visitors comes from one address unless it passes theirs on (`X-Forwarded-For`), so keep it well above the pages opened there in a busy minute |
| `booking_views_per_hour` | `60` | How many page views of one event booked on another website are counted from one address in an hour, so nobody can fill the numbers with made-up visits. More aren't counted; the page still opens. Many people on one Wi-Fi or mobile network share an address |
| `reminder_hours` | `24` | How many hours before an event starts its reminder is sent (the message *Reminder before the event*), 1 to 168. `0`: never by itself, only with the button *Send reminder* |
| `agenda_end_after_hours` | `3` | An agenda session nobody ended on the day counts as over this many hours after its expected end, 1 to 24 |
| `crew_per_event_max` | `20` | The most crew one event can have |
| `feedback_starts_per_minute` | `120` | How many feedbacks can be started from one IP address in a minute. A whole hall may be on one Wi-Fi |
| `feedback_steps_per_minute` | `1500` | How often a feedback form can be opened and its pages saved from one IP address in a minute |
| `feedback_lookups_per_hour` | `300` | For how many feedbacks from one IP address in an hour it is looked up whether the email or mobile has an account (both the same one's: the name isn't asked). After that everyone is asked their name. `0`: never looked up |
| `feedback_visitor_days` | `90` | After how many days the IP address and browser of a feedback are deleted. `0`: never |
| `feedback_max_questions` | `30` | How many questions a feedback form may have, in every organisation (7 to 100). A form that has more already can still be changed |
| `crew_access_hours_after` | `24` | How many hours after an event ends its crew can still open its pages (no end time: after the day it starts) |

**Emails of the time to book** (with iquesters/notifications): the *please pay* and *changed* emails get `{{deadline}}`, until when the places are held in the person's own time (empty without a time to book, so they read as before); not paid in time sends *Time's up* (`event.registration.expired`) with the order reference. Run `php artisan db:seed --class="Iquesters\Notifications\Database\Seeders\NotificationsSeeder"` (or open the Templates page once) so the platform's wording picks up `{{deadline}}`; an organisation's own changed wording keeps theirs.

**The time to book needs the scheduler** (`php artisan schedule:work`, or cron running `schedule:run` every minute): `event:expire-bookings` runs every minute. Opening the seat map, the event page or My events also cancels the ones that ran out, so seats come back even without it.

## Messages

`EventNotifications` declares them (foundation `Messages`), each on a hook that is fired where it happens (foundation `Hook`). iquesters/notifications (1.6 or newer) sends them; without it nothing is sent. The organisations switch them on and off and change their wording there.

| Hook | What it carries | Messages |
|---|---|---|
| `event.registration.made` (a paid event) | | `event.registration.received` (to pay) or `event.registration.confirmed` (nothing to pay, someone comes in person) |
| `event.registration.changed` (before paying) | `changes` in words, `previous_total` | `event.registration.updated`, or `event.registration.confirmed` when nothing is left to pay |
| `event.registration.online` (confirmed, someone in it joins online) | | `event.online.join` |
| `event.registration.cancelled` | `by`: see below | See below |
| `event.cancelled` (published, not over) | | `event.cancelled`, to everyone registered |
| `event.moved` (published, not over; another start or place) | `old`: `starts_at`, `times_utc`, `location_type`, `venue`, `address` | `event.moved`, to everyone registered, except those joining online when only the venue changed |
| `event.reminder` (once an event, `reminder_hours` before; or an organiser presses *Send reminder*) | | `event.reminder`, to everyone registered, off by default |
| `event.message` (an organiser presses *Send* in *Send message*) | `subject`, `message`, `channels` (e.g. `email`, `whatsapp`), `registrations`: their ids, or null for everyone; a test also `test`: the organiser's name, email, mobile and user id | `event.message`, to those registrations by those channels only; a test only to the organiser |
| `event.agenda_session.cancelled` (*Cancel* on a session of the agenda) | `session`: `uid`, `title`, `starts_at` | `event.agenda_session.cancelled`, to everyone registered for a published event, off by default. Nothing when it is put back |
| `event.crew.added` (an admin added someone to the crew) | `contact`: the email or mobile the admin typed | `event.crew.added`, only to that address: the admin can see in *Sent messages* where it went, and the account may have another one. Times in the organiser's zone while the person's own isn't known |

| `by` | Who cancelled the registration | Message |
|---|---|---|
| `person` | The person registered | `event.registration.cancelled`, off until the organisation switches it on (below) |
| `organiser` | An organiser | `event.registration.cancelled_by_organiser` |
| `order` | An admin, by cancelling its order | `event.registration.cancelled_by_organiser` |
| `time` | Not paid in time | `event.registration.expired` |
| `deletion` | Their account was deleted | None |
| `system` | Its order was cancelled by the system | None |

- `event.registration.cancelled` starts off. Until version 1.15 the setting `email_on_cancel` decided it for the whole app; the migration copied that to the switches: where it was off, off for every organisation; where it was on, as each organisation had it, and on for new ones too (the platform's row of the message is on). In *Sent messages* a cancellation now shows as skipped where the message is off.
- `event.registration.cancelled_by_organiser` isn't sent once the event itself is cancelled or over.
- Cancelling an event leaves its registrations as they are.
- A message to everyone goes to each registration's registrant, confirmed or still to pay, read 100 at a time.
- The reminder needs the scheduler too: `event:send-reminders` runs every five minutes, and notes on the event (`reminded_at` in `event_metas`) that it went; the note goes when the event is moved to a date whose reminder is still to come.
- The button *Send reminder* on the Attendees page (`POST /events/manage/{uid}/reminder`, `Support\EventReminder`) sends the same message and makes the same note, so it doesn't go by itself afterwards. It can be pressed again later; a double click sends once. It asks the notifications module which channels are on for the organisation, and sends nothing where none is.
- The button *Send message* there (form schema `event-message`, `Support\EventMessage`, `EventMessageController`) sends what an organiser writes. Its wording around that text names the event and is the app's own (`platform`): no organisation can change it. It is on at first for email and WhatsApp, and like every message to everyone it needs the platform's queue.
  - `GET /events/manage/{uid}/message/channels`: the ways to choose from; one that is off is `disabled`, with the reason as its `hint`.
  - `GET /events/manage/{uid}/message/people`: everyone registered and not cancelled, by name (`value` is the registration's uid).
  - `POST /events/manage/{uid}/message/preview`: the message as the first person gets it, as HTML (`html`), and how many get it. Sends and saves nothing. 120 a minute.
  - `POST /events/manage/{uid}/message`: `by` (channels), `to` (`everyone`, `chosen` with `people`, or `me`: a test), `subject` (needed for email, up to 150 letters), `message` and `last` (when the last one went, as the page showed it: a double click sends once). 10 a minute, tests included.
  - The text has at most 600 letters as soon as a channel other than email is chosen (`EventMessage::SHORT_MAX`), else 5000 (`EventMessage::MAX`).
  - It is noted on the event (`messaged_at` in `event_metas`) and in the activity log (`event.message_sent`: how many registrations, which channels, never the text). A test is not noted there.

## Access

- **Manage events:** super-admin, and organisation admins for their organisations (`Iquesters\Organisation\Support\OrganisationAccess`).
- **See and register:** members of the organisation (published and cancelled events); for public events, anyone signed in.
- **Crew:** what their duties at that event say, until `crew_access_hours_after`: `EventAccess::may($user, $event, EventCrew::FOOD)`, true for the event's admins too. Check it wherever crew can come; they are in no organisation. Their routes leave out foundation's `EnsureHostAccess` for the same reason, and `AgendaRun` names the event's organisation for the save (`OfOrganisation`).
- `EventAccess` holds these rules; `EventRegistrar` registers and cancels (capacity checked under a lock).
