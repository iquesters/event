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
| `email_on_cancel` | `false` | **Email the person when they cancel their own registration** (`event.registration.cancelled`): it is cancelled and their places are free for others. Off: nothing, as before. Not when an admin cancels it. Shoz: on |
| `public_requests_per_minute` | `1500` | How often one address may ask for the public events (lists, an event, its seats: `/api/event/v1/public/…`) in a minute; more get an error (429) until the minute is over. At least 60. A website that asks for all its visitors comes from one address unless it passes theirs on (`X-Forwarded-For`), so keep it well above the pages opened there in a busy minute |
| `booking_views_per_hour` | `60` | How many page views of one event booked on another website are counted from one address in an hour, so nobody can fill the numbers with made-up visits. More aren't counted; the page still opens. Many people on one Wi-Fi or mobile network share an address |

**Emails of the time to book** (with iquesters/notifications): the *please pay* and *changed* emails get `{{deadline}}`, until when the places are held in the person's own time (empty without a time to book, so they read as before); not paid in time sends *Time's up* (`event.registration.expired`) with the order reference. Run `php artisan db:seed --class="Iquesters\Notifications\Database\Seeders\NotificationsSeeder"` (or open the Templates page once) so the platform's wording picks up `{{deadline}}`; an organisation's own changed wording keeps theirs.

**The time to book needs the scheduler** (`php artisan schedule:work`, or cron running `schedule:run` every minute): `event:expire-bookings` runs every minute. Opening the seat map, the event page or My events also cancels the ones that ran out, so seats come back even without it.

## Access

- **Manage events:** super-admin, and organisation admins for their organisations (`Iquesters\Organisation\Support\OrganisationAccess`).
- **See and register:** members of the organisation (published and cancelled events); for public events, anyone signed in.
- `EventAccess` holds these rules; `EventRegistrar` registers and cancels (capacity checked under a lock).
