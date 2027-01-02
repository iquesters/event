# Event API (`/api/event/v1`)

Declared in `composer.json` (`extra.platform.api`), routes in `routes/api.v1.php`. Answers use foundation's envelope (`response_schema.data`; lists have `response_schema.meta.pagination`). Times are UTC (ISO 8601, `2027-01-03T04:30:00Z`); apps show them in the phone's own zone.

After adding or changing routes on a server that caches routes, run `php artisan route:cache` again (deploys do).

## Events anyone can find (no sign-in)

| | |
|---|---|
| `GET /public/events` | Public events; signed in, also the person's organisations' members-only ones. `q`, `when=upcoming\|week\|past`, `mode=in_person\|online`, `price=free\|paid`, `organisation`, `mine=1`, `page`, `per_page` (max 50). Events of a test organisation (`is_test` in `organisation_metas`) come last in every order. |
| `GET /public/events/{uid}` | One event: the card, the description, tickets, seats left, going / interested, the viewer's `registration_status`, `register_url`. |
| `POST /public/events/{uid}/booking-views` | Someone opened the page of an event booked on another website: `agent` (their browser or phone), and from an app `place: "app"`. Who it was is made here from the address the request comes from: a website must pass its visitor's address on (`X-Forwarded-For`, from a proxy the server trusts). At most `booking_views_per_hour` of one event are counted from one address, those of this app's own event pages included; the answer is the same when it isn't counted. The event's own admins aren't counted. |

Every event has `booking`, how people book it:

```json
{
  "mode": "external",                // own: they register here (the rest is null) | external: on the organiser's website
  "open": true,                      // they can book now
  "closed_reason": null,             // why not, when they can't
  "url": "https://tickets.example.com/…", // the link itself, only while open
  "label": "Get passes",             // the button
  "price_text": "From ₹2,000",       // as typed (price_label: the same, or "See booking site")
  "host": "tickets.example.com",
  "open_url": "https://…/e/{uid}/book" // an event's details only: what the button opens
}
```

The button opens `open_url` in the browser, without signing in, with `from=page` or `from=app` added: it counts the click and sends them on. Asked with someone's sign-in, `open_url` is signed and says for two hours whose button it is, so their click is saved with their account; use it as given and never share or cache it. For `external`, `registration_open` is false and registering, the total and holding seats are refused, so an app that doesn't know `booking` shows "Bookings are taken on …".

Signed in means the website's session, or an app's `Authorization: Bearer {token}` (Sanctum).

## Feedback (no sign-in needed)

A feedback form, filled in page by page (`PublicFeedbackApiController`, `Services\FeedbackFlow`). Each call saves at once.

| | |
|---|---|
| `GET /public/feedback/{uid}` | The form (`{uid}`: also an event, for its first open form): `event` (`title`, `organisation`, `cover_url`), `open`, else `reason_title` and `reason` (closed, or not open yet); open also `step` (`email`, `phone`, `name` or `questions`: where this person starts), `name` (signed in), `pages` (the fields of each page, and `consent`; the site makes the words *Terms* and *Privacy Notice* in its label links), `questions` (`id`, `type`, `rating_style`: `stars`, `emoji`, `numbers` or `words` for a rating, `required`, `field`, whose `helperText` is the question's description) and `last` (asked with the last question). |
| `POST /public/feedback/{form}/responses` | The first page: `{email, consent: true}` (signed in: what `step` asks, or nothing). Answers `uid`, `token`, `step`, `name`. |
| `PATCH /public/feedback/responses/{uid}` | One page: `{phone_code, phone}`, `{name}` or `{email}`. Answers the next `step` (`name` is left out only when the email and the mobile are both the same account's, so the answer never says that one of them has an account), and `name` when it may be said. |
| `PUT /public/feedback/responses/{uid}/answers/{question}` | `{value}`, or `{skip: true}` when it isn't required. |
| `POST /public/feedback/responses/{uid}/submit` | `{wall, wall_name}`: the comment on the event's screen, and with the name (else *Anonymous* there). Finished: the token no longer works. |
| `GET /public/feedback/responses/{uid}` | Where they were, with the answers so far. |

The calls for a response need its `token` in the header `X-Feedback-Token` (for 24 hours); without it, 404. A website must pass on the visitor's IP address (`X-Forwarded-For`), or all its visitors share one limit, and their browser (`User-Agent`).

## My events (sign-in needed)

| | |
|---|---|
| `GET /me/registrations?when=upcoming` | The person's registrations for events not over yet, soonest first. Only those holding places (confirmed, awaiting payment, payment being checked). |
| `GET /me/registrations?when=past` | Registrations for events that are over (any status), latest first. |
| `GET /me/registrations/{uid}` | One registration, plus `people`, `note`, `join_url`, `maps_url`, `registered_at`. |

A registration:

```json
{
  "uid": "01M9…",
  "status": "registered",            // registered | awaiting_payment | payment_under_review | cancelled
  "status_label": "Confirmed",       // "Event cancelled" when the event is
  "people_count": 2,
  "attend_label": "1 in person · 1 online",
  "checked_in_at": null,
  "pass_code": "01M9…",              // what the pass's QR holds; only once confirmed (null while waiting to pay, or cancelled)
  "short_code": "K7M4QX",            // its 6-character code, with pass_code and like it; show it as "K7M 4QX"
  "order_uid": "01M9…",              // paid registrations: pay or see it, /api/payment/v1/me/payments/{order_uid}
  "to_pay": false,
  "pay_by": null,                    // waiting to pay: the time to book (UTC), a countdown; not paid by then, it's cancelled
  "cancel_reason": null,             // cancelled: why, e.g. "Not paid in time"
  "event": { "uid": "…", "title": "…", "starts_at": "…", "where_label": "…", "colors": { "from": "…", "to": "…" }, … }
}
```

- `join_url` (the online link) is given only once the registration is confirmed, and only to people joining online (an online event, or someone in the registration chose Online).
- Someone else's registration answers 404.
- `pass_code` is the registration's uid. The organisers scan it on the website's check-in page (*Attendees → Check-in*). `checked_in_at` is when its first person came.
- `short_code` is typed in there when the QR can't be scanned. It is unique within the event, not over all events. Letters and digits that look alike (0 and O, 1 and I, L) and vowels aren't used.

## How many tickets are left

`GET /public/events/{uid}` says it in words, worked out from the share left (`Support/PassesLeft.php`), so every app says the same:

- each of `tickets`: `availability` (`available`, `filling_fast`, `low`, `sold_out`) and `availability_label` ("Only 3 left"; null while there are plenty or there is no limit).
- `passes`, the event as a whole: `availability`, `label` ("Tickets available", "Only 5 tickets left"; in the app's word for a ticket), `note` (e.g. full in person, still open online; else null) and `sold_out` (nobody can register because of it: leave the register button out).

A ticket's limit, the event's places and, with seating, the free seats it is for all count. Unpaid orders and kept seats are taken until they run out; the seats the viewer keeps are free to them. In the registration form a sold-out ticket's option has `disabled: true`.

## Seats (Venue and seating)

When an event has seating, `GET /public/events/{uid}` says `seating: true` and gives `venue` (name, address, city).

- `GET /public/events/{uid}/seats`: the seat map. `hold_minutes`; `arrangement` (how the venue is set up for this event, e.g. Theatre); `categories` (the price categories in order: `name`, `color`, `tickets` with name and price); and `zones` front first: `uid`, `name`, `gate`, `color`, `numbered`, `capacity`, `left`, `tickets` (name, price: a seat here is that ticket, by its zone or its category), and where it is: `arrangement`, `floor` (null with one floor), `side` (`left`, `centre`, `right` or null for the whole width), `kind` (`numbered`, `tables`, `open`), `tables` (true: each row is a round table, its label the table's number), `category`. Numbered zones and tables add `aisles` (an aisle after these seat numbers) and `rows` (`label`, `count`, `taken`, `blocked`, `mine`, and `category` when the row's differs from its zone's); open zones add `mine` (places the viewer keeps). Signed in, the viewer's own seats are under `mine`, not `taken`. Apps draw floors as tabs and a floor's blocks side by side (zones with the same `floor`, `side` set).
- `POST /me/events/{uid}/seats/hold` `{ seats: [keys] }`: keeps those seats for `hold_minutes` (the viewer's earlier ones go back; `[]` lets them all go). Answers `held`, `taken` (someone else has them) and `until` (null when every seat asked for is already the viewer's registration's own, as when changing who comes). The time runs from the first seat chosen: choosing again while seats are kept keeps it.
- A seat's key is `{zone uid}/{row}/{number}` (`…/A/12`); an open zone's place is the zone's uid, once per place.
- `quote` and `register` take `seats: [keys]`, one for each person coming in person, in order (the registrant, then the guests); each person's ticket comes from their seat: the ticket for its zone, else for its category. Without `seats`, the best seats left for each person's ticket are given. A seat taken meanwhile is refused with a message.
- `GET /me/registrations/{uid}`: each person has `seat` ("Stalls A12") and `gate`.

## Agenda (days and sessions)

When an event has the *Agenda* feature (`schedule` in the API and the database), `GET /public/events/{uid}` gives `schedule` (null otherwise):

- `days`: each with `uid`, `label`, `date`, `starts_at`, `ends_at` (UTC, ISO 8601), `coming` (signed in: whether the viewer comes that day) and `sessions`.
- A session: `uid`, `title`, `description`, `speakers` (a list), `starts_at`, `ends_at`, `room` (`name`, `note`), `limited`, `capacity`, `seats_left`, `full`, `status`, `over`, `planned_starts_at`, `planned_ends_at`, `reserved` (seats the viewer holds), `max_seats` (how many they may reserve: them and their guests), `has_online`, and `online_url` only for confirmed pass holders, not for a cancelled session.
- `status` is what the session is right now: `planned`, `live`, `ended` or `cancelled`. Where nobody runs the agenda it goes by the clock; where an organiser does (*Run the agenda*), by what was pressed. `over` is true for `ended` and `cancelled`, for app versions that don't know `status`.
- `starts_at` and `ends_at` are always the time expected now. `planned_starts_at` and `planned_ends_at` have the time from before it was changed on the day; null: that one didn't change.
- `ask_days`, `may_change_days`, `may_reserve` say what the viewer can do.

Signed in (`/me/events/{uid}/…`), each answering `{ schedule, my_schedule }`:

- `POST sessions/{session}/reserve` `{ seats }` (default 1): reserve at a limited session, or change how many. A full session, too many seats or an unconfirmed pass comes back as an error under `seats`.
- `POST sessions/{session}/cancel`: give the seats back.
- `PUT days` `{ days: [day uids] }`: change the days they come (when the event asks); a full day comes back under `days`.

When the event asks, the registration form has a `days` checkbox field (`options`: one per day, `value` = the day's uid, `disabled` when full, `hint` with the places left); `register` takes `days: [uids]`. `GET /me/registrations/{uid}` adds `days` (the labels chosen, `[]` = every day) and `my_schedule` (the sessions reserved, each with its `day`).

### Running the agenda (the organisers' page)

Each press on *Run the agenda* is saved through foundation's business entity API, by the rules of `AgendaRun`: only who manages the event, else 404.

`PUT /api/foundation/v1/business-entity/update/event-agenda/{event uid}`

| `action` | Also sends |
|---|---|
| `start`, `cancel` | `session` (its uid) |
| `end`, `start_next` | `session` (the one that is on), `later`: `move` brings the later ones forward when it ended early |
| `time` | `session`, `minutes` (-15 to 15), `later`: `move` or `keep` the later ones, when it runs into the next one or when less time lets them start earlier. More time for one already past its end counts from now |
| `reschedule` | `session`, `starts_at`, `ends_at` (as typed, in the organiser's zone), `room` (its uid, empty: none). A cancelled session is put back |
| `undo` | `uid` of the press |

- `token` is the room's code from the last answer. `start`, `end`, `start_next` and `time` need it; `reschedule` and `cancel` are checked only when they send one.
- The answer, and that of the page's own data, is the agenda now (`AgendaBoard::run()`): `now`, `day`, `days`, `rooms` (each with `token`, `undo` and its `sessions` with `state` and `buttons`) and `warnings`.
- **409** with `response_schema.errors.code`:
  - `changed`: someone changed that room meanwhile; `agenda` is the agenda now.
  - `choose`: `move` and `keep` show what each would do; `minutes` when a session ended early. Send it again with `later`.
  - `wait`: the press to undo is still being written. Ask again after a second.

### Days and sessions (the organisers' page)

Its forms save through foundation too, with the module's own rules: only who manages the event, with *Agenda* on, else 404. Anything not listed stays closed.

| Under `/api/foundation/v1` | Saves | Rules |
|---|---|---|
| `PUT entity/update/events/{event uid}` | `ask_days` | `AgendaLinkRules` |
| `PUT entity/update/event_days/{uid}` | `label`, `starts_at`, `ends_at`, `capacity` | `AgendaDayRules` |
| `POST entity/store/event_rooms?event={event uid}`, `PUT entity/update/event_rooms/{uid}` | `name`, `capacity`, `note` | `AgendaRoomRules` |
| `DELETE entity/delete/event_rooms/{uid}` | Its sessions stay, without a room | `AgendaRoomRules` |
| `POST entity/store/event_agenda_sessions?event={event uid}` | A new session | `AgendaSessionAddRules` |
| `PUT business-entity/update/event-agenda-session/{uid}` | A session as its form has it, with the `agenda_token` it was opened with: 422 when the agenda changed since | `AgendaSessionRules` |
| `DELETE business-entity/delete/event-agenda-session/{uid}` | **409** with the reason when it was started or has reserved seats | `AgendaSessionRules` |

What the session's form opens with comes from the page: `GET /events/manage/sessions/{uid}`.

### Crew, check-in and food (the organisers' and the crew's pages)

Saved through foundation too, with the module's own rules. Who may not gets 404.

| Under `/api/foundation/v1` | Who | Saves | Rules |
|---|---|---|---|
| `POST business-entity/store/event-crew?event={event uid}` | Admin | `contact` (email or WhatsApp number with its country code), `name`, `duties`: the account if there is none, the crew member and the duties. **409** `full`: the event has as many crew as allowed | `EventCrewRules` |
| `PUT business-entity/update/event-crew/{uid}` | Admin | `duties` | `EventCrewRules` |
| `DELETE business-entity/delete/event-crew/{uid}` | Admin | Removes them; the account stays | `EventCrewRules` |
| `PUT business-entity/update/event-check-in/{registration uid}` | Check-in | `person` (their place on the pass, 0: who registered), `at` (`day:{uid}`, `session:{uid}`; none: the event) | `CheckInRules` |
| the same, with `undo: true` | The event's admins | That person's check-in at that place is undone | `CheckInRules` |
| `POST entity/store/event_meal_servings?event={event uid}` | Food | `code`: a scan | `MealScanRules` |
| `POST entity/store/event_meal_serving_items?scan={scan uid}` | Food | `person`; for a free registration `meal` (the kind), as it doesn't say who eats what | `MealServingRules` |
| `PUT entity/update/event_meal_serving_items/{uid}` | The event's admins | `undo: true` | `MealServingRules` |

- `POST /events/manage/{uid}/check-in` (`code`, `at`) shows who is on a pass and saves nothing. **422** with `errors.code`: `not_found`, `other_event`, `not_confirmed`, `no_seat`, `stale_place`.
- Each of them answers the pass as the page shows it: `uid` (for food: the scan's), `title`, `short_code` (the ticket's), `note`, `people` and `counts` (check-in) or `totals` (food). A row of `people`, those still to come first: `send` (what to send for them), `name`, `detail` (seat, *Online*), `meal` (`label`, `mark`: `veg`, `non_veg` or null), `done` (*Checked in 3 Jan, 1:05 PM*), `none` (why there is nothing to do), for food `uid` (for Undo).
- **409** with `response_schema.errors.code` when nothing is saved: `already` (another door or counter was faster, or all the food is given), `no_seat`, `not_in`, `stale_place`, `not_found`, `other_event`, `not_confirmed`, `no_meal`, `not_given`. With `already` the pass as it is now is in the errors too.
- The registration is locked meanwhile, so nobody is checked in, or gets food, twice.

## Registering from the app (sign-in needed)

| | |
|---|---|
| `GET /me/events/{uid}/registration` | `{kind: free\|paid, may_register, reason, registration, form: {fields, submit_label}, values}`. `form.fields` is the website's form schema (sections, text, select, radio, checkbox, repeater; `showWhen` / `requiredWhen`); `values` its prefill. When `may_register` is false, `reason` says why and `registration` is the one they have. |
| `POST /me/events/{uid}/quote` | Paid only: the filled form in, `{lines, donation, discount, code, total}` out. A line: `who`, `ticket`, `price`, `discount` (what a code takes off it). `code`: null, or `{code, ok, message}` for the code typed in; after 15 different codes refused at the event, `ok` is false with *Too many codes tried. Please try again in N minutes.* (10 minutes from the last one; `register` then refuses a code on `errors.code` too). 60 a minute. |
| `POST /me/events/{uid}/register` | The filled form (only the fields shown). Answers `registration` (`uid`, `status`, `status_label`, `order_uid`, `to_pay`); for a paid event, pay `order_uid` through the payment API. A 422 has `errors` keyed by field (`guests.0.relation`). 10 a minute. |

## The viewer on event cards

With a session or Bearer token, every event card (lists and one event) says where the viewer stands:

| Field | Meaning |
|---|---|
| `registered` | any active registration: confirmed, waiting to pay, or payment being checked |
| `registration_status` | `registered` (confirmed), `awaiting_payment`, `payment_under_review`, or `null` |
| `to_pay` | `true` while it waits to pay: show **Pay now**, not "You're going" |
| `my_registration_uid` | one event only: the viewer's registration (its pass, or Pay now, through `/me/registrations/{uid}`) |
| `my_pay_by` | one event only, while it waits to pay: the time to book (UTC; `null`: no time limit). Show a countdown; not paid by then, it's cancelled |

## The registrant's own actions (sign-in needed)

`GET /me/registrations/{uid}` has `actions`: `{may_cancel, may_change, may_edit, feedback: {open, reason}}`, by the event page's rules. Then, with the **event's** uid:

| | |
|---|---|
| `POST /me/events/{uid}/cancel` | Cancel, unpaid: with the time to book on, until payment details are sent (also after *Continue to payment*); off, until they go on to pay. Not once paid or being checked: the reason comes back as a 422. |
| `GET` / `POST /me/events/{uid}/change` | Paid, until payment details are sent and within the time to book (setting off: until they go on to pay): the registration form again, filled in (no Terms); the change keeps the order and its number at today's prices, and opens it again if they had gone on to pay. The `GET` says `seating` (the app shows the seats step first, the registration's seats already chosen). Answers `{uid, status, order_uid, to_pay, pay_by, message}`; the time to book carries on. |
| `GET` / `PUT /me/events/{uid}/details` | Correct names, mobiles, meals… until registration closes (people can't be added or removed here). |
| `GET` / `POST /me/events/{uid}/feedback` | The event's first open feedback form on one page: `{open, reason, form}`; send `q{question id}` answers. |
