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
- `pass_code` is the registration's uid. The organisers' check-in by scanning it is not built yet; the code is ready for it.
