# Event API (`/api/event/v1`)

Declared in `composer.json` (`extra.platform.api`), routes in `routes/api.v1.php`. Answers use foundation's envelope (`response_schema.data`; lists have `response_schema.meta.pagination`). Times are UTC (ISO 8601, `2027-01-03T04:30:00Z`); apps show them in the phone's own zone.

After adding or changing routes on a server that caches routes, run `php artisan route:cache` again (deploys do).

## Events anyone can find (no sign-in)

| | |
|---|---|
| `GET /public/events` | Public events; signed in, also the person's organisations' members-only ones. `q`, `when=upcoming\|week\|past`, `mode=in_person\|online`, `price=free\|paid`, `organisation`, `mine=1`, `page`, `per_page` (max 50). |
| `GET /public/events/{uid}` | One event: the card, the description, tickets, seats left, going / interested, the viewer's `registration_status`, `register_url`. |

Signed in means the website's session, or an app's `Authorization: Bearer {token}` (Sanctum).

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
  "order_uid": "01M9…",              // paid registrations: pay or see it, /api/payment/v1/me/payments/{order_uid}
  "to_pay": false,
  "event": { "uid": "…", "title": "…", "starts_at": "…", "where_label": "…", "colors": { "from": "…", "to": "…" }, … }
}
```

- `join_url` (the online link) is given only once the registration is confirmed, and only to people joining online (an online event, or someone in the registration chose Online).
- Someone else's registration answers 404.
- `pass_code` is the registration's uid. The organisers scan it on the website's check-in page (*Attendees → Check-in*); then `checked_in_at` is set.

## Registering from the app (sign-in needed)

| | |
|---|---|
| `GET /me/events/{uid}/registration` | `{kind: free\|paid, may_register, reason, registration, form: {fields, submit_label}, values}`. `form.fields` is the website's form schema (sections, text, select, radio, checkbox, repeater; `showWhen` / `requiredWhen`); `values` its prefill. When `may_register` is false, `reason` says why and `registration` is the one they have. |
| `POST /me/events/{uid}/quote` | Paid only: the filled form in, `{total, lines}` out. 60 a minute. |
| `POST /me/events/{uid}/register` | The filled form (only the fields shown). Answers `registration` (`uid`, `status`, `status_label`, `order_uid`, `to_pay`); for a paid event, pay `order_uid` through the payment API. A 422 has `errors` keyed by field (`guests.0.relation`). 10 a minute. |

## The viewer on event cards

With a session or Bearer token, every event card (lists and one event) says where the viewer stands:

| Field | Meaning |
|---|---|
| `registered` | any active registration: confirmed, waiting to pay, or payment being checked |
| `registration_status` | `registered` (confirmed), `awaiting_payment`, `payment_under_review`, or `null` |
| `to_pay` | `true` while it waits to pay: show **Pay now**, not "You're going" |
| `my_registration_uid` | one event only: the viewer's registration (its pass, or Pay now, through `/me/registrations/{uid}`) |

## The registrant's own actions (sign-in needed)

`GET /me/registrations/{uid}` has `actions`: `{may_cancel, may_change, may_edit, feedback: {open, reason}}`, by the event page's rules. Then, with the **event's** uid:

| | |
|---|---|
| `POST /me/events/{uid}/cancel` | Cancel (not once paid, or gone on to pay: the reason comes back as a 422). |
| `GET` / `POST /me/events/{uid}/change` | Paid, before going on to pay: the registration form again, filled in (no Terms); the change keeps the order and its number at today's prices. Answers `{uid, status, order_uid, to_pay, message}`. |
| `GET` / `PUT /me/events/{uid}/details` | Correct names, mobiles, meals… until registration closes (people can't be added or removed here). |
| `GET` / `POST /me/events/{uid}/feedback` | `{open, reason, form}`; send `q{question id}` answers (and `anonymous` when the event allows it). |
