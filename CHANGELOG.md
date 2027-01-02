# Changelog

All notable changes to `iquesters/event` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added (2 Jan): a message in the organiser's own words
- **Send message on the Attendees page**: an organiser writes a subject and a text, chooses Email, WhatsApp or both, and sends it to everyone registered or to people they pick from a list with a search box. It can also go once the event has started or is over.
- **The event is always named in it**: its name, date and link (in the email also the place) are part of the message *Message from the organiser* (`event.message`), whose wording an organisation can't change.
- **A preview while it is written**: how many people get it, how many of them have an email and a mobile, and the email and the WhatsApp message as the first of them gets them.
- **\*Bold\* and \_italic\_ as in a WhatsApp chat**, line breaks and links in the email. WhatsApp takes no line breaks inside a text, so its lines become one paragraph there; it starts on a line of its own.
- **A test first**: *Only me, as a test* sends it to the organiser's own email and mobile, with *[Test]* before the subject. The window stays open, to send it to the others then.
- **It says how many it reaches**: people without an address for the way chosen aren't counted, and when nobody has one nothing is sent (e.g. by WhatsApp alone for a free event, where no mobile is asked).
- **A double click sends once**, and someone who cancelled meanwhile doesn't get it. The window shows when the last one went (`event_metas`, key `messaged_at`); the activity log keeps how many registrations and which ways, never the text. The reminder isn't touched: it still goes by itself.
- With WhatsApp the text has at most 600 letters, else 5000. A way that is off for the organisation is greyed out with the reason; while the platform's message queue is off, nothing can be sent.
- Needs user-interface 2.18 and, where it is installed, notifications 1.6. After the update run the seeders of this module and of notifications.

### Added (1 Jan): feedback from anyone, page by page
- **An event can have several feedback forms** (e.g. *Food* and *Whole event*), each open or closed, with its own questions, results, CSV and QR poster: *Feedback > Feedback forms*, the standard list page. What an event had so far becomes its first form.
- **Nobody needs to sign in.** A form asks the email (with a checkbox: the person agrees to the Terms and Privacy Notice and knows that the details are collected on behalf of the organiser), the mobile, the name, then one question at a time, and saves every page at once, so unfinished feedback is kept too. Someone signed in isn't asked what their account has; the name isn't asked either when the email and the mobile are both the same account's. Only one of them has an account: the name is asked as for everyone else, so nobody can find out who has one. The same person can send several.
- **Each form has its own address, `/feedback/{uid}`**, on the public site (needs shoz-site 0.9 there). Older posters keep working. On a site without a separate public site the same address opens that form on one page, signed in. The button on the event's page and the app up to 0.9 show the event's first open form.
- **The rating on the event's screen and page counts only people registered for the event, and only the newest feedback of each person for each form** (one given signed in to their own account counts before one with only their email or mobile typed): anyone with the link can answer, under any email and again, so somebody could push what the hall sees. *Results* still shows everything.
- **Responses**: a list of everyone who answered, registered or guest, finished or not. An organiser can remove a made-up one. *Results* can show only the people registered. A super admin also sees the IP address and the browser.
- **Protection**: limits for each address (settings `feedback_starts_per_minute`, `feedback_steps_per_minute`, `feedback_lookups_per_hour`; the first also for the form on one page), a response is changed only with its own token and not once it is sent, a field only programs fill in, and the name of an account is said only when its email and its mobile are both typed. A comment of someone who isn't signed in, or isn't registered for the event, always waits for approval before the screen shows it; of someone who is, only the first one for each form goes on at once (where the organiser wants no approval). In the CSV nothing people typed runs as a formula.
- **The organiser chooses how each rating looks**: stars, emoji, numbers (1 to 5) or words (Poor to Excellent), on the *Questions* page under *Answer*. The answer stays 1 to 5, so results and CSV are the same and the look can be changed later. New column `event_feedback_questions.rating_style`; ratings so far are stars.
- **A description for each question** (optional, up to 255 letters), on the *Questions* page. People see it under the question; in the API it is the `helperText` of the question's `field`.
- **How many questions**: the *Questions* page recommends about 7. The new setting `feedback_max_questions` (30; a super admin sets it for all organisations) is the most a form can have.
- **Results**: a clearer page. The overall rating with its stars at the top, a card for each question with its average, how many gave which rating and the share, yes and no as one bar, and the comments side by side.
- **The hall screen has a new look**: the event's picture, name, date and organiser at the top, the rating with its stars, and a QR code. The comments are small solid blocks that float up under *What people are saying* and come round again, each with the stars and a face for its rating (`RatingStyle::FACES`; 4 and 5 have three faces that take turns); a new one comes in next. Happy faces and stars rise from the foot of the screen, and party poppers go off when a comment comes in. Only what changed is drawn again, so nothing jumps. Above the QR code three questions with their ratings: the stars fill and the number counts up, and every few seconds one of them turns over to a random other question. They are counted like the rating at the top (`questions` in the screen's data). On a screen that stands upright the comments are in two columns, with the ratings and the QR code below them. An app sets its own colours, background, QR code and faces in `event::screen.look`.
- **Another module can add its page to one of an event's menus**: `Support\EventMenus::add($menu, $key, $entry)`. The photo screen of social-engagement 1.3 is under *Feedback* this way.
- **Another module can make a screen for the hall too**: the shared style and script are now `event::screen.base` and `event::screen.tools`, and `EventScreens::key()` and `byKey()` give the key in the screen's address and the event it belongs to.
- **On the screen with the name and profile image or without**: under *Show my comment on the screen at the event* a second tick *With my name and profile image*. The picture is the one of the account signed in, or whose email and mobile were both typed; without one the screen has the initial. Without the tick the screen says "Anonymous"; the organiser still sees the name under *Responses*. New column `event_feedback_responses.wall_name`; comments given before this release show without name and picture there: nobody was asked about the picture.
- **"Don't show my name with my answers" is no longer asked**, and the event form has no *Attendees may stay anonymous* any more. Feedback given without a name before stays without one.
- **The IP address and browser are deleted after `feedback_visitor_days`** (90; `0`: never), every day by `event:prune-feedback-visitors`.
- New tables `event_feedback_forms`, `event_feedback_form_metas` and `event_feedback_response_metas`; `event_feedback_responses` has `email`, `phone`, `matched_user_id`, `completed_at` and a `user_id` that may be empty. Run the module's seeder after the migration.
- **Deleting an account** also empties the feedback it gave without signing in, and any other with its email or mobile that belongs to no other account (from another account's only that email or mobile goes). Merging two accounts keeps all feedback of both.

### Added (1 Jan): the reminder with a button
- **Send reminder on the Attendees page**: an organiser sends the message *Reminder before the event* to everyone registered when they press it, until the event starts. A window asks first: how many registrations get it, by email or WhatsApp, and when the last one went. Where the message is switched off, or the platform's message queue is off (then no organisation can switch it on), it says so and sends nothing. A double click sends once.
- **The setting `reminder_hours` can be 0**: then no reminder goes by itself, only with the button. After the button the automatic one doesn't follow.

### Fixed (2 Jan): the cover on this module's public page
- **The public event page shows the cover 16:9, and 4:3 on phones**, as the small pictures under the cover field show it. It was 4:3 everywhere and cut the sides off.

### Changed (31 Dec): one size for the cover
- **The size for a cover is 1920 × 1080 (16:9), and cards show its middle, 1440 × 1080 (4:3).** The form says the suggested size right under the field. Choosing a cover opens a box of that shape: move and zoom the picture, a blue frame marks the middle, and small pictures show how it will look on the event page, the cards, a phone and your lists.
- **Every place shows a cover in one of these two shapes, always filled**: the event page 4:3, an event's overview 16:9, the organisation's event list 4:3 (they were a square and 3:1). In the banner of the events home page the words are beside the picture, below it on a narrow screen, no longer behind them. A picture of another shape is cut to fill its place.
- Needs user-interface 2.17.

### Fixed (31 Dec): a day the event no longer has
- **A day outside the event's dates goes also when someone was checked in there and it was undone.** It stayed in the event.

### Fixed (30 Dec): after the review
- **The entrance answers as fast with many people registered**: the numbers at the top read everyone's chosen days in one query, not one for each registration at every scan and slide.
- **A check-in page still open at a session that was cancelled** lets nobody in there any more: it says its place has changed and to choose again.

### Added (30 Dec): an organisation with a coming event stays active
- **An organisation can't be made inactive while it has events that are published and not over yet** (`Support\OrganisationInUse`; needs organisation 2.10, with an older one nothing changes): its admins and crew would be out, and people could still register. The message names the events. Cancel them first, or wait until they are over. Drafts, cancelled and past events are not in the way.
- **The other way round, an event can't be published while its organisation is inactive.** One that was already published there can still be changed and cancelled by a super-admin.

### Changed (30 Dec): venues are easier to read
- **The Venues list** shows each venue with a coloured badge (in use or not), its address, how many people it holds and its zones (record component `venue.summary`). It opens in split view.
- **An opened venue** (`venue.details`, the view mode of the form `event-venue`) shows every detail: the address with a link to the map, tiles, each arrangement with its zones (how many, category, floor, side, entrance) and behind *Seats* the rows, aisles, blocked seats and shape; the seat plan is in it.
- **How many a venue holds** is that of its biggest arrangement ("Up to 546 people"). Before, all arrangements were added up, though it is set up in one at a time.
- `/events/manage/venues/data/{uid}` has also what `Support\VenueCard::details()` gives.

### Changed (30 Dec): Manage events is easier to read
- **The list shows each event as a card**: its cover (or its initials in its colour), a coloured status badge, and with icons when, where and how many registered (record component `event.summary`).
- **An opened event** (`event.details`, the view mode of the form `event-details`) shows when and where, its numbers as coloured tiles, then sections with an icon each: tickets (highlighted, with until when an early price lasts), agenda (from, to, fixed times), about, features, details: everything the form holds. *Edit* opens the form as before.
- **Its many buttons are five menus**: *Attendees*, *Crew*, *Agenda*, *Feedback* and *View*. A menu shows only what the event has; nothing is removed.
- `/events/manage/data` has `status_tone`, `cover_url`, `place_label` and `registered_label`; one event also what `Support\EventCard::details()` gives. The seeder gives a list made earlier its components; an admin's own `row_component` stays.

### Added (30 Dec): Show and Hide in the feedback wall's list
- **Each comment has its *Show* and *Hide* button in the list**: one press, without opening it. The number still waiting goes down with each. Needs user-interface 2.16 and the module's seeder.

### Added (29 Dec): crew for an event
- **Crew**, in the event's links: the standard list page (`/list/{table}?event={uid}`) with its *Add crew* button. An admin adds people by email or by WhatsApp number with its country code and ticks what each one does: *See attendees*, *Check-in*, *Food*, *Run the agenda*, *Screen*. Only what the event has is offered. Someone without an account gets one that is not verified until they sign in (iquesters/user-management; without it there is no *Add crew*). A member of the organisation, or someone with a ticket, can be crew too, and crew buy tickets like anyone else.
- **An invitation** (`event.crew.added`, by email on by default) to the address the admin typed, with the link to their crew dashboard: a card for each duty, with its numbers. Without signing in as that person the link opens nothing. In the list, someone added by mobile is shown by the mobile's last digits, never by an email the admin didn't know.
- **Crew do only their duties, only at that event**, until 24 hours after it. The pages for check-in, the agenda and the screen are the admins' own; a new link for the agenda screen or a new address for the hall screen is only for admins. They see a small attendee list without email, mobile, amounts or notes. After signing in, crew land on their crew dashboard (`EventCrew::workPage()`): of the event that is on, else the next one. Until their time is over they also get in on a site for hosts only (foundation `host_admins_only`) and see their own events, payments and organisation there, as a member does; the admins' pages stay closed.
- **Food**: a pass is scanned and the page shows everyone on it with their meal (a small green or red mark for the kind). Each person's food is given by a slide, which a tap doesn't move. One meal for each that was booked, over the whole event, also with several counters at once. The scan and each person's food are kept, with time and who gave it. A free registration doesn't say who eats what: there the rows are meals.
- **Check-in person by person**: a scan shows everyone on the pass by name and saves nothing; each one is checked in by a slide. Scanned again, those still to come are on top, below them who is in, with the date and time. Where it checks in is only shown when there is more than one place (days, sessions with a limit), with today's entrance chosen; *Change* opens the others. The counts of a day, a session and the event are people who came, no longer whole passes. Check-ins from before are copied, one for each person. The registration's `checked_in_at` is when its first person came.
- **Undo is only for the event's admins**, at check-in and for food, for one person, at any time: scan the pass.
- **The camera closes when it has read a pass**, and the snackbar says so with its code; after each slide it says who is checked in or got their food. Times on the crew's pages always have AM or PM.
- **When the camera can't start**, the page says so in plain words and to type the code, no longer the browser's own technical text.
- **Check-in saves through foundation**: the business entity `event-check-in` (`CheckInRules`), into the new table `event_person_checkins`. `POST events/manage/{uid}/check-in` only shows a pass now; `check-in/undo` and `EventSchedule::checkInDay()`, `undoDay()`, `checkedInOn()`, `checkInSession()` and `undoSession()` are gone. `event_day_checkins` and `event_agenda_session_reservations.checked_in_at` aren't written any more; the next release drops them.
- **A 6-character code on every ticket** ("K7M 4QX"), for when a QR can't be scanned: typed in at check-in and at the food counter. **API:** `short_code` next to `pass_code`.
- Two settings: `crew_per_event_max` (20) and `crew_access_hours_after` (24).
- **Needs foundation 2.10 and user-interface 2.16.** Run `php artisan migrate` (new tables, the code for the registrations there are, and the check-ins there are) and the module's seeder (statuses, entities, two business entities, forms, tables).

### Added (28 Dec): the agenda, planned in the event form and run on the day
- **Run the agenda**: start, end, start the next one, 5 to 15 minutes more or less, reschedule, cancel, and Undo. When a change runs into the next session the organiser chooses: move the later ones or keep their times. Free time is used first, a session with a **fixed time** never moves, and another room is never touched. Two organisers at once: the second press is refused and shows the agenda as it is.
- **An item stays between the event's start and its end**, in the *Agenda* step and on *Days and sessions*: a new or changed time outside is refused. One nobody touched is left as it is, and on the day everything can move past the end.
- **What is on now**: a session stays *Now* until someone ends it, or 3 hours after its expected end, a setting: `agenda_end_after_hours`. Where nobody runs the agenda it goes by the clock, as before; a session without an end now lasts until the next one in its room, not only the moment it starts.
- **A cancelled session** takes no more reservations, isn't a place at the door any more, and keeps the seats people reserved. **A session that was started, or has reserved seats, can't be deleted.**
- **The event moves to another date: its days and sessions move with it**, by the same number of days. Not once a session was started.
- **A new message**, *Session cancelled* (`event.agenda_session.cancelled`), to everyone registered, off by default. Notifications sends nothing to everyone yet.
- **API:** each session has `status`, `planned_starts_at` and `planned_ends_at`; `over` is true for a cancelled one too (docs/developer/api.md).
- Each press and what it changed is kept (`event_agenda_changes` and three more tables), written by a queued job. **Needs foundation 2.9 and the queue worker.** Run `php artisan migrate` and the module's seeder (the statuses in master data, two business entities, the event form).

### Changed (28 Dec): *Days and sessions* saves through foundation
- **Rooms and sessions can be deleted on this page**, with the form's own Delete. A session that was started or has reserved seats is refused, with the reason. The sessions of a deleted room stay, without a room.
- **Its messages are the form's own**, in the snackbar; the green bar at the top is gone.
- **Saved by foundation's rule**: a day, a room, a new session and *Which days will you come?* through the entity API, changing or deleting a session through the business entity `event-agenda-session`, each with the module's own rules. Their history is written by the queued job. The page's own save addresses are gone (docs/developer/api.md).
- **Someone who doesn't manage the event gets 404** when saving here, as on *Run the agenda*.
- Neither can be deleted while a press on *Run the agenda* is still being written to the history: "One moment, this is still being saved."
- Run the module's seeder (the forms and the business entity). **Needs user-interface 2.15** (`composer.json`): with an older one a refused Delete shows no reason.

### Fixed (28 Dec): the link to join a cancelled session
- **API:** a cancelled session has no `online_url` any more, also for people with a pass. The website and the app didn't show it.

### Changed (28 Dec): "event session" is "agenda session" in the code and the database
- The old name was easily mixed up with the application's sign-in sessions. **Tables**: `event_agenda_sessions` and `event_agenda_session_reservations`, renamed with their rows, indexes and foreign keys; the names saved in entities, permissions, the activity log, forms and tables move with them. **Models**: `EventAgendaSession`, `EventAgendaSessionReservation`; the relations are `agendaSessions()` and `agendaSession()`.
- The words people read, the API and the web addresses stay as they are.
- **A normal deploy, no planned pause:** where people have registered, the old names stay as views of the new tables, so the version before goes on working meanwhile. The next release drops them. On a copy of such a database use `php artisan migrate:fresh --drop-views`.

### Added (28 Dec): messages when a registration or an event is cancelled, moved or near
- **An organiser cancels a registration** (or an admin its order): the person gets a message, by email unless the organisation switches it off. Before, nobody told them. Not once the event itself is cancelled or over.
- **To everyone registered**: the event is cancelled, its date or place changed (with the old ones), and a reminder before it starts, off by default. The reminder goes once, 24 hours before, a setting: `reminder_hours` in *Modules > Settings*; an event moved to a later day gets one for its new date. Notifications sends nothing to everyone yet.
- The messages there were stay as they are.
- **The setting `email_on_cancel` is gone:** whether people get a message when they cancel their own registration is now only the switch in *Notification settings*. `php artisan migrate` copies what the app had: off, then off for every organisation; on, then as each organisation had it. New organisations start the same way as the app had it, and a new app starts with it off. The next release removes the stored value.
- **Email is marked *Recommended* too** in *Notification settings*, for every message except the ones about cancelling your own registration and the reminder. What is on or off stays as it is.

### Changed (28 Dec): messages through hooks
- **What happens is fired as a hook** (`event.registration.made`, `.changed`, `.online`, `.cancelled`, `event.cancelled`, `event.moved`, `event.reminder`), and the messages are declared on it (docs/developer/configuration.md). `EventNotifications::available()`, `registered()`, `updated()`, `timeUp()`, `cancelled()` and `joinOnline()` are gone.
- **Needs foundation 2.9**, and notifications 1.5 where it is installed: an older one doesn't hear the hooks. Run `php artisan migrate` (a new table, `event_metas`) and the module's seeder.

### Fixed (28 Dec): made-up page views of an event booked on another website
- **Nobody can make up visitors any more**: `POST public/events/{uid}/booking-views` took the visitor's code (`who`) from the request; now the server makes it from the address the request comes from, and `who` is ignored. A website must pass its visitor's address on.
- **At most 60 page views of one event are counted from one address in an hour**, a setting: `booking_views_per_hour` in *Modules > Settings*. One limit wherever the page is opened: the website, the app and this app's own event pages. More aren't counted; the page still opens.

### Fixed (28 Dec): online events booked on another website
- **The signed-in pages say that the event is online** (its page and the events list), or that people can also join online.
- **The public page no longer promises the link to join**: the other website sends it.

### Changed (28 Dec): an event's buttons are at the top
- **Manage events: the buttons of an event (Attendees, Free passes and codes, Seats, Event page …) are above its details**, not under them, and each opens in a new tab. Run the module's seeder after the update.

### Added (27 Dec): an event people book on the organiser's own website
- **How people book**, in the first step (*Basics*), for super admins only and event by event: here (as before), or *On another website* with its **booking link** (https only, at most 500 characters, a wa.me link works), the button's text and a price text. The *Features*, *Tickets* and *Feedback* steps, places, food and the link to join online go then, and are switched off when it is saved; *Registration open* and the first and last day still decide when people can book. The organisation's admins don't get the choice: they see the link on the *Review* step, with *Test link*, and edit everything else.
- **The event page's button opens that link** in a new tab, without signing in, and says who handles payment and refunds. Nobody registers here: the registration form, the total, seats and registering refuse it. The price text stands where the price was (*See booking site* when there is none, never *Free*), and the *Free* and *Paid* filters leave the event out. Cancelled, over or closed: the usual message, no button.
- **An event people have registered for can't move to another website.**
- **Clicks and page views are saved** (`event_booking_visits`, no screen yet): event, organisation, time, where, phone or computer, the booking site's name. A click also saves who it was, for safety and security: the account of someone signed in, else the IP address and browser; a page view doesn't. Nothing is kept in the browser: a visitor is a code that is another one the next day. Bots, link previews, a repeat within 5 seconds and the event's own admins aren't counted.
- **API:** every event has `booking` (docs/developer/api.md); an event's details add `open_url`. `POST public/events/{uid}/booking-views` counts a view.
- Needs user-interface 2.14. Run `php artisan migrate` (new columns and one new table) and the module's seeder (the event form).

### Changed (27 Dec): more people at once on the public events
- **One address may ask for the public events 1500 times a minute** (it was 60), a setting: `public_requests_per_minute` in *Modules > Settings*. A website asks for all its visitors from one address, so 60 was soon used up when many people came at once, and they got an error.

### Changed (24 Dec): record a payment from the registration
- **A registration waiting for payment has *Record a payment*** in place of *Pay page* (which only opens for the person who pays): payment's form with the order filled in, for someone who paid the organisers directly. The pay link to send stays. Needs the next payment release; with an older one there is no button.

### Added (24 Dec): test organisations' events come last
- **Events of an organisation marked as a test come after the others** in the public list, whichever order is chosen (needs organisation 2.9; with an older one nothing changes).

### Changed (24 Dec): the newest event first
- **Manage events lists the event created last first**, not by the event's own date. A column header still sorts by that column.

### Changed (24 Dec): the organisation is chosen only at the top
- **The Registrations report has no Organisation filter any more**: with one organisation chosen at the top it shows that one, with *All organisations* every one, and the Organisation column says which.

### Added (24 Dec): an organisation's own member questions in the Registrations report
- **The *Columns* list of the Registrations report has what the organisation asks its members when they register** (the membership module's `MembershipDetails::fields()`, e.g. *Studied up to*, *Year of passing*, *Left after class*), not ticked at first. An organisation that asks nothing has none. The answers are those of the person who registered, not of their guests; they can be sorted and downloaded like the other columns.
- **Each that is a list or a number has a filter** (e.g. *Year of passing*: 2020), there while its column is shown (needs the report module's filters that come with a column; with an older one they are always there).

### Fixed (23 Dec): choosing between several tickets
- **The Ticket field is required and has no *Chosen for me* where nothing can decide it**: two or more tickets fit the person, and no membership or seat narrows it. Before, the form could be left as it was, showed no price, and only the bill said *Choose a ticket*. Where age, membership or a seat decides, *Chosen for me* stays.

### Added (23 Dec): when registration opens
- **First day and time to register** (`registration_opens_at`, *Registration* step of the event form), like the last one. Before it, the event is shown with "Registration opens on ...", nobody can register, and *Can still register* leaves it out. An organiser can add people to a paid event, and those already registered can change theirs. Empty: open straight away, as before. Run `php artisan migrate` (it only adds a column) and the module's seeder (the event form).
- **API:** an event's details have `registration_opens_at` (UTC) while registration hasn't opened yet; otherwise it is null.

### Fixed (22 Dec): the total before registering
- **An event with two or more tickets to choose from showed ₹0**: the total ignored the ticket picked for the person or a guest. The order itself always charged the right one. While none is picked, the line says *Choose a ticket* instead of only a dash.

### Fixed (22 Dec): updating the database
- **The conversion of registrations can run again after it stopped halfway** (`php artisan migrate`): nothing is lost and nothing is there twice. A value longer than its column is cut, instead of stopping it.

### Changed (22 Dec): the kinds of meal come from master data
- **Veg and Non-veg are the first choices of the master data list "Meal"**: a super admin adds (Jain, Vegan …), renames or hides one, and every form, count and download follows. A hidden one stays on the registrations that have it.
- A registration's meals are rows (`event_registration_meals`), one for each kind, in place of the columns `veg` and `non_veg`; the counts are copied by the migration. Run the module's seeder after the update.
- A free event's form and API ask `meal_count_{kind}` instead of `veg` and `non_veg`.

### Added (22 Dec): a new version cuts nothing off
- Seats held while someone registers keep their time.

### Added (22 Dec): a new version doesn't break a payment
- **No booking is cancelled as "Not paid in time"** while a new version goes live; its time goes on afterwards.

### Fixed (22 Dec): what a person downloads about themselves
- **A change of a registration is with that registration**, no longer with whoever made it: an organiser's file had other people's changes. Run the module's seeder after the update.

### Changed (22 Dec): an event's forms are built when they are opened
- **No copy of a form is saved for each event any more**: registering and changing a registration, add attendee, correcting details (the person's and the admins'), change days, a free event's own form and feedback are built each time they are opened (`EventForms::live()`, user-interface `LiveForms`). A new price, day, question, code, or a choice changed in master data shows at once. Their names, addresses and fields are the same, so installed apps keep working.
- Migration `2026_12_22_000010_remove_event_form_copies` removes the copies saved before; its `down()` builds and saves them again. The shared forms (event, registration, cancel, codes, venue…) are still saved by `event:seed`.
- Gone, as nothing needs rebuilding: `EventForms::syncPaid()`, `syncFeedback()`, `syncMyDays()` (now `myDaysFormFor()`), and the rebuild after each product change.

### Added (22 Dec): History tab
- **Records open with a History tab** for super-admins and the organisation's admins. After the update, run the module's seeder once: it adds the tab to the tables.

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_event_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0.

### Added (22 Dec): who registered, who was let in, who changed the event
- **The module writes in the activity log** (foundation `ActivityLog`; the actions and their words: `EventActivity::ACTIONS`), always with the event's organisation: a registration made, changed and cancelled (by the person, an organiser, with its order, or by the system when it wasn't paid in time); check-in and its undo, at the entrance, for a day and for a session; an event created, changed (old and new values, ticket prices included), published, cancelled and deleted; days, rooms, sessions, venues, seating layouts, blocked seats, free passes and discount codes; the attendee list and the feedback downloaded (how many rows). Never a name, email, mobile, gender, note or answer: only uids, counts, statuses, amounts and the names of the fields. One line in the Laravel log for each too.
- `EventSchedule::undoDay()` and `undoSession()` say whether there was a check-in to undo.
- A session's `speakers` are marked personal in the entity definitions: run `php artisan event:seed`.

### Fixed (22 Dec): errors nobody saw
- An event shown without its prices, without how many tickets are left or without its map, a zone whose seats can't be read, and a seat that couldn't be given for another reason than being taken now leave a warning in the log (once for each page view, `PageWarnings`). What the pages show is as before.
- The log lines of a free pass or discount code have its uid, no longer the code itself.

### Added (22 Dec)
- **Its tables are registered as entities** (EventSeeder): whose record it is, which fields are personal (masked in the activity log, in a person's export), what each belongs to. The generic entity API may only read them, and only platform admins; nothing changes for the module's own pages. Run `event:seed`.

### Changed (22 Dec): no JSON in the event's tables (team rule)
- **An event's settings are columns** (migration `2026_12_22_000001_event_settings_to_columns`): `paid_settings`, `features` and `screen` are gone. The child age, *ask for a donation*, *registering is joining*, the food (`meal_mode`, `meal_price`, `meal_required`, `meal_product_id`), the feature packs (`feature_schedule` … `feature_stay`) and the screen's settings (`screen_message` … `screen_theme`) are columns of `events`; the tickets are rows of the new `event_tickets` (models `EventTicket`, `EventProducts::ticketRows()`), the screen's slides rows of `event_screen_slides`. Every event is converted when migrating; `down()` puts the JSON back.
- **A registration's people, days and changes are tables** (migration `…000002_registration_people_days_edits_tables`): `people` → `event_registration_people` (a column for each thing the module knows: name, email, mobile, gender, meal, ticket, seat…), with what a module adds (e.g. a member's school details) in `event_registration_person_metas`; `days` → `event_registration_days`; `edit_history` → `event_registration_edits` (one change a line, in `what_changed`). Code reads them with `peopleList()`, `savePeople()`, `dayIds()`, `saveDays()`, `recordEdit()`, `edits`.
- **A venue's stage per arrangement is a table** (migration `…000003_venue_stages_table`): `event_venues.plans` → `event_venue_stages`.
- *Already paid this membership?* reads commerce's line notes as columns and metas (commerce 2.4).
- Each migration's `convert()` is public, so a tool bringing in another app's events (Shoz's `site:import-organisation`) converts them the same way.
- Checked on a copy of a real database: forward and back again gives the same JSON, every kind of value included.

### Changed (22 Dec): lists from master data
- **A guest's relation and a person's gender are master data** (foundation `MasterList`): an admin renames, reorders or hides a choice and every registration form, the checks and the attendee list follow at once. Relation is the new list `relation` (its first choices are the old ones; `event:seed` writes the missing ones, never undoing an admin's change); gender is foundation's list `gender`, without *Prefer not to say*. A hidden choice saved before keeps its words. Meals stay in the code: veg and non-veg are counted in their own columns.
- The apps' forms (event API) get the options filled in (`EventForms::served()`), as the website's get them from user-interface's form API. Needs **user-interface 2.12** (options inside a guest's card) and **foundation 2.7**. After updating, run `php artisan event:seed`.
- `EventRegistration::GENDERS` is deprecated: use `genders()`, `genderLabel()`; `relations()`, `relationLabel()` for relations.

### Added (22 Dec)
- Tests for the food at an event (`EventMealsTest`): a paid meal's product and order line, switching it off, a required meal, online people, events from before the setting, a free event's veg and non-veg counts.

### Added (21 Dec)
- **Your own gender filled in when registering** for a paid event, once you have saved it in your profile; until then a tick box under *Gender*, *Save my gender to my profile and fill it in next time*, starts unticked (foundation `PersonGender`). Never for a guest, nor when an admin adds someone. After updating, run `php artisan event:seed`. Needs foundation 2.7.

### Fixed (review, 21 Dec)
- **A payment sent just as the time to book runs out keeps the booking** (`EventBooking::expireDue()`): the job cancelled bookings as it had loaded them, so one whose payment details came in while it was still busy with the others was cancelled too. Each is looked at again, and its order once more when it is locked (commerce `OrderService::expire()`, needs commerce 2.3).
- **Switching from online to in person checks the days' limits** (*Change my details*, `EventRegistrationEditor`): only the event's places were checked, so a full day could take more people. The days they come need room for them too (*Day 1 is full.*), with the event locked while it is saved; an organiser may still switch anyone.
- **A zone or price category that tickets are for can't be removed or renamed away** from the venue (`EventVenues::save()`): the tickets of an event not over yet were left for seats that no longer exist. The form names the ticket and the event.

### Added (21 Dec)
- **An event says how many tickets are left, by the share left** (`PassesLeft`): nothing while there are plenty, *Filling fast* from 30% left, *Only N left* for the last 10% (3 at least, 50 at most, never before half are sold), *Sold out*. The event API sends it for each ticket (`availability`, `availability_label`) and for the event (`passes`: `label`, `note`, `sold_out`), so the website and the app say the same; the event's own pages use it too. It counts the ticket's limit, the event's places and, with seating, the free seats the ticket is for; unpaid orders count as taken until they run out. In person full but online open: a note says so.
- **Sold out is shown before registering**: a sold-out ticket can't be chosen in the registration form of the API, and a sold-out event's form says *Sold out.*
- **The event API says when the viewer's booking ran out of time** (`my_expired_note`): with no registration now and the last one cancelled as *Not paid in time*, the attendee's note (`EventBooking::TIME_UP_NOTE`), so apps can say the booking expired instead of only offering to register again. Null otherwise.

### Fixed (review of #19, 19 Dec)
- **An old seat hold no longer stops a registration**: seats held on an earlier visit gave *Time's up!* even when registering without seats. It still shows when the seats chosen now ran out.
- **Changing who comes checks the days' limits** also when the days aren't sent with the change.
- **The blocked-seats preview has its own rate limit**: it shared one with the venue preview.

### Fixed (19 Dec)
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added (19 Dec): reports
- **Numbers on the Event dashboard** (`Reports\EventNumbers`): *Upcoming events*, *People expected* (confirmed, at upcoming events, with their guests), *New registrations* and *Checked in* this month.
- **The Registrations report** (`Reports\RegistrationsReport`, shown by `iquesters/report`): one row per registration with the event, name, people, whether they came, status and amount; filters Event, Status and Came; quick filters Confirmed and Checked in; totals Registrations, People, Checked in, Cancelled and Paid; charts Registrations over time, By status and People by event; a row opens the registration.

### Added (19 Dec)
- **The phone box on the registration forms** (paid registration, and changing a registration): the country code in the mobile's box, and *Verify* on the person's own email and mobile (`codeField`, `verify: "self"`; not when an admin adds someone). An event's forms are rebuilt when the event is saved.

### Added (18 Dec): an email at each step of a booking
- **Time's up email** (`event.registration.expired`): not paid in time, the person gets *Time's up! We held your spot for {event}, but the payment for order {reference} didn't come through in time, so your places went back up for grabs. Still want in? Book again while places last.* Only where there's a time to book.
- **Cancelled email** (`event.registration.cancelled`) when someone cancels their own registration (paid but not yet paid, or free): *As you asked, your registration … is cancelled … You're welcome back while places last.* New setting `email_on_cancel`, off as before (Shoz turns it on); not sent when an admin cancels.
- **A WhatsApp line for each booking message** (booked, confirmed, changed, *Time's up*, cancelled, the online link), e.g. *You're registered for Annual Meet (Sat, 3 Jan, 6:00 PM IST, School Auditorium) for 4 people. See you there!* with the event or pay link; *Recommended* for *confirmed* and *Time's up*. Sent only where iquesters/notifications has WhatsApp set up and the organisation switched the message on (its Notification settings); the registration's mobile is passed along.
- **The please-pay and changed emails say until when the places are held** (`{{deadline}}`: *Your places are on hold until 6:15 PM IST: pay before then, or they go back to everyone else.*), in the person's own time; empty without a time to book.

### Changed (18 Dec)
- **Friendlier words when the time to book runs out** (your ask): the attendee reads *Time's up! We held your spot, but the payment didn't come through in time, so your places went back up for grabs. Still want in? Book again while places last.* (API `cancel_note`; the stored reason stays *Not paid in time* for organisers); seats expiring while choosing: *Time's up! Your seats were held for a while…*; the running clock: *Your seats are on hold: pay within 12:34.*

### Fixed (18 Dec, QA)
- **Events on the host for organisers:** with the attendee pages on the public site (`public_pages` off, host.shoz.in), *Events* sent everyone to the public site, also an organiser who is a member of another organisation. Someone who can manage events now goes to *Manage events*; others still go to the public site. The other attendee pages are unchanged.
- **The organiser's logo** on the event page and in the public API is the versioned address (`OrganisationProfile::logoUrl()`, when the organisation module has it), so a changed logo shows at once.

### Fixed (17 Dec): a booking left unpaid kept its seats for ever
- **The time to book** (setting `booking_minutes`, 0 = off as before; a super admin sets it, Shoz 25): one clock from the first seat chosen (without seats, the details saved) through the payment, only where places are limited (seating or a places limit). Payment details not sent by then: the registration and its order are cancelled (`cancel_reason` *Not paid in time*), the seats and places go to others, and the order can't be paid late (commerce `pay_by`). Payment details sent in time stop the clock; a payment turned down gives a new time. New command `event:expire-bookings`, scheduled every minute (needs the scheduler); the seat map, the event page and My events also cancel the ones that ran out. Run `php artisan migrate` (`event_registrations.pay_by`, `cancel_reason`).
- **Seats are kept while choosing for the time to book** (was always 10 minutes; still 10 with the setting off), and the clock carries on from the first seat: registering after it ran out asks to choose the seats again.
- **With the time to book on: change and cancel until the payment details are sent**, also after *Continue to payment* (the order opens again with the new total). Was: neither once they had gone on to pay, so an unpaid booking couldn't be let go. Once the details are sent, the reason says to contact the organisers. Off (sites that don't set it): as before, fixed at *Continue to payment* (`EventBooking::open()`).
- **A payment turned down runs out too:** the new time to pay it gets is kept (the registration and the order), and not paid again by then it's cancelled like any other.
- **The countdown** on the event page (web), and `pay_by` / `my_pay_by` / `cancel_reason` in the API (My events, the registration, the event, register and change answers).

### Fixed (16-17 Dec, host testing)
- **Editing a venue no longer deletes its blocks.** Saving the venue form removed every zone (Eloquent's `Collection::except()` compares model ids, not the uids the form sends), then "updated" the deleted rows; with seats taken at an event it refused instead. Now only blocks taken out of the form go (`EventVenues::save`; test in `EventVenueLayoutTest`).
- **Past paid events show their price** on cards ("₹600", not "Paid"): with no ticket on sale any more, the prices the tickets had (`PublicEvents`).

### Added (16-17 Dec)
- **Venues: Add and Edit are pages of their own** (`/events/manage/venues/create`, `/{uid}/edit`), the zones beside the live seat plan on a wide screen; the venue's record shows its plan to look at, and **Edit** opens the edit page (`modes.view.editUrl`). On the edit page **a click on a seat** writes it into its zone's *Seats nobody can choose* (or takes it out), saved with the form (`POST /events/manage/venues/blocked` works out the list, nothing saved).
- **Any venue's layout (data):** a block's place on its floor's plan, its angle, rows starting further in (*Rows that start further in*, "A-B: 2") and straight or curved rows (*More*); each set-up's stage (place, width, angle, shape: front, thrust or arena). `GET /events/manage/venues/{uid}/layout/data`, `PUT /events/manage/venues/{uid}/layout`; the seat map API gives `x`, `y`, `angle`, `curve`, rows' `offset` and the `stage`. Migration `2026_12_16_000001_add_placement_to_event_venues` (columns added only).
- **The event form:** the saved venue and how it is set up are chosen in *When and where* (in person): choosing one fills the place, address, city and Maps link in and turns *Venue and seating* on (the Seating step is gone). A pass's *Seats it is for* lists only that venue's categories and blocks (as set up). *Last day and time to register* (was "Register by"), with a line saying what it does. The colour has ready swatches beside the picker.
- **Settings** `require_end_time` and `require_maps_link` (off by default; Shoz turns them on): an event must say when it ends, and one in person must have a Google Maps link (typed, or the saved venue's).


### Fixed (review of #19, 16 Dec)
- **Deleting an account gives back its places at sessions.** Its upcoming registrations were cancelled in one query, so the cancel hook that frees a registration's session reservations didn't run, and limited sessions stayed fuller than they were (`AccountData::erase`).
- **Undoing the move to UUIDv7** (`2026_12_09_000002_event_uids_to_uuid7`, `down()`) also gives paid orders' lines (`order_lines.meta` event and registration) their old ids back, so they still find their registrations.

### Tests (15 Dec, evening)
- `EventSeatingCombinationsTest`: seating with the event's other choices, all through the app's API: a free event (a seat for each person, the best left, the event page's Register, cancelling); in person or online (only people coming get seats, *Choose one seat.*); round tables, rows numbered 1, 2, 3 and standing in one hall, with passes for any seat (General, Child) next to the VIP tables' and Standing's; a free event of several days (one seat for the whole event, the days changed, seats kept); a paid event of two days with passes for one block each.

### Added (easier venues and events, 15 Dec)
- **Venue form: Start from a ready-made layout** (a new venue): a hall with an aisle, a theatre with three blocks and a balcony with prices, round tables, an open lawn, or one hall set up two ways. Picking one fills the zones in to change (asked first if zones are already typed).
- **Venue form: live seat plan.** Under the zones, the seats as people will see them, drawn again a moment after each change (`POST /events/manage/venues/preview`, nothing saved); a zone that can't be drawn yet says what it needs ("Balcony: write its rows, e.g. A-C: 10").
- **Venue form: shorter zone cards.** Aisles, seats nobody can choose, rows with another category, floor, side, entrance and arrangement are under *More* in each zone (open by themselves when one is filled in).

### Changed (15 Dec)
- **Organisation is picked** in the new event and new venue forms when you run one organisation only.
- Clearer words: the Seating step says where to add a venue; *Registration is paid* is now *People pay to register* (with what ticking it does).

### Fixed (review, 15 Dec)
- **Event days are the event's own dates**, whoever looks: the days of a schedule, its start and end and a day's door place are read in the app's time zone (`LocalTime::typedZone()`), not the viewer's.
- **A day someone chose is kept** when the event's dates change (it isn't deleted while registrations have it).
- **Changing a registration counts its own places once**: a day full except for this registration's own people doesn't refuse it.
- **Free seated events keep the seats chosen** (the app's free registration sends `seats`), and a person's own seats kept while choosing are let go when they get their seats.
- **Saving a venue keeps its zones** (and people's seats in them): the form sends each zone's id.
- **Codes can't be guessed.** Someone whose codes were refused 15 times at one event (different codes, while the total is worked out or when registering) waits 10 minutes before any code works for them again: *Too many codes tried. Please try again in 10 minutes.* The same wrong code counts once, so typing a code or changing other fields with it in the box doesn't add up. The website's `pay-quote`, `pay-register` and `pay-register/change` routes have a rate limit too.
- **Each rate limit counts on its own.** Laravel's plain `throttle:N,1` keeps one count per person across every route that has one, so taps on the seat map and total updates counted towards *register*'s 10 a minute: registering could fail with *Too many attempts*. Every route of this module now has its own count (`throttle:N,1,event-…`); holding seats allows 60 a minute.
- **A seat with tickets of its own stays theirs**: an *Any seat* ticket (e.g. a free Child ticket) can't take a seat that some ticket is for (its zone's or its category's), also when that ticket isn't for this person; without choosing, people on an *Any seat* ticket get seats no ticket of its own is for.
- **A door set to a place that is gone** (a session deleted, its limit removed) refuses with *reload the page and choose where you check people in* (`result: stale_place`, 422), instead of checking the person in for the whole event.
- **Deleting an account**: a registration for an event the organisers cancelled no longer holds it up (nothing could be paid, changed or cancelled there).
- **Merging accounts**: when the kept account's registration for an event was cancelled and the other account's is live, the live one moves to the kept account (the cancelled one stays behind, both marked as the same person).
- **A paid event's forms after the move to UUIDs**: the event page rebuilds them whenever it shows one (to correct your details too), so *Correct details* works before anything else rebuilt them. Forms are compared as data when checking whether they changed (MySQL keeps JSON in its own spacing and key order), so they are no longer written again on every page view.
- **Can still register** (`available=1` and its count) keeps an event today with no end time once it has started, until the end of its day, as its page does.
- **Needs commerce 2.3 and user-interface 2.11** (`composer.json`): discount codes (`ProductDiscount`, `DiscountCodes`) and the steps form; earlier releases stopped at boot with *Class not found*.

### Changed (you and your guests asked alike)
- **Setting `mobile_label`** (default *Mobile (WhatsApp)*): the mobile number's label on the registration forms, the same for the person registering and each guest (it was *Mobile (WhatsApp)* for you and *Mobile* for guests). `EventWords::mobile()`. A guest's meal and *in person or online* are buttons, as yours are (they were drop-downs). Run `php artisan event:seed` for the forms.
- The app form API (`GET /api/event/v1/me/events/{uid}/registration`) uses the app's word for a ticket (setting `ticket_word`, e.g. *Pass*), as the website's forms do.

### Changed (seats kept while registering)
- **The time runs from the first seat chosen**, as on ticket sites: changing or adding seats while some are kept keeps that time; only when none are kept does a new 10 minutes start.

### Fixed (changing who comes, with seating)
- **Changing who comes starts from the seats already yours**: the change form API (`GET /api/event/v1/me/events/{uid}/change`) says `seating`, so the apps open the seats step first. Holding seats your registration already has counts them as held (not taken), and `until` is null when nothing new is kept (no countdown for your own seats). Saving the change keeps them.

### Added (any venue's layout)
- **A venue laid out as it really is**: each zone (block) can be **round tables with chairs** (`1-10: 8`: tables 1 to 10, 8 chairs each) besides numbered rows and open space; sit on a **floor** (Ground, Balcony: a tab each for attendees) and a **side** (Left, Centre, Right: blocks side by side); have a **price category** (VIP, Gold, Silver, Regular or any name, each with its own colour) and **rows with another category** (`A-C: VIP`); and belong to an **arrangement** (Theatre, Banquet) when the venue is set up in more than one way. An event chooses its arrangement on the Seating step (`events.venue_arrangement`, null: the venue's first). New columns `event_venue_zones.arrangement`, `floor`, `side`, `category`, `row_categories`, `events.venue_arrangement` (migration `2026_12_14_000001`, adds only). `EventVenues::arrangements()`, `SeatLayout` row categories, `Seat::fits()` / `fitsFor()`.
- **A ticket is for some seats**: *Seats it is for* is a zone or a price category (`zone` = a zone uid or `cat:Gold`), so one VIP ticket covers every VIP seat, whichever block. Choosing a seat picks its ticket (its zone's, else its category's); the best seats left are found for each person's ticket. The seat map API gives `arrangement`, `categories` (with their tickets' prices) and each zone's `arrangement`, `floor`, `side`, `kind`, `tables`, `category`, and a row's own `category` (docs/developer/api.md).
- **Block a seat with a click**: on a venue's seat plan, an organiser clicks a chair so nobody can choose it, and again to free it (`POST /events/manage/venues/{uid}/seats`). A seat someone has at an event can't be blocked; seats held for someone registering are let go. The zone's *Seats nobody can choose* follows, and the venue's form shows it at once (user-interface's `ui:record-changed`).
- **The seat plan in 3D**: chairs with a back and a seat, rows curving and growing towards the back, the stage as a platform, a legend of the categories, floors one above the other, blocks side by side and round tables with their chairs, on the venue's plan and an event's **Seats** page.

### Changed (venues)
- A zone's fields sit in lines in the venue form (what it is; its rows; aisles, blocked seats, other categories; price category, floor, side; entrance, arrangement), each with a short hint, and the zones table takes the whole width. Run `php artisan event:seed` for the form.
- A zone's name must differ only within its arrangement (Theatre and Banquet may both have a "Hall"). A zone can't move to another arrangement while an event uses it; an event's venue or arrangement can't change once people have seats.

### Changed (event form, seating)
- **The event form has one step per part, down the left** (user-interface's `"stepsNav": "side"`): Basics (title, organisation, type, description) · When and where · Page look · Features · Seating · Registration · Tickets · Feedback · Review. Page look, Features, Seating and Feedback say *Optional*. **Seating** is its own step, shown while *Venue and seating* is ticked; the venue field moved there from Features. Editing an event, any step opens at once and Save is on every step. Run `php artisan event:seed` for the form. Needs user-interface with `stepsNav`.
- **A venue's seat plan**: a venue's record shows its **Seat plan** (`GET /events/manage/venues/{uid}/plan`, a section of the `event-venues` table's record): the stage, then each zone front to back with its entrance, rows, seat numbers, aisles and the seats nobody can choose, as people will see it. An event's **Seats** page draws the same plan with who sits where (`manage/partials/seat-plan`). `EventSeating::venueMap()`.

### Fixed (seating)
- **Balcony rows written `AA-DD` are AA, BB, CC, DD**, as theatres name them; they made AA, AB, AC … DD (82 rows). `AA-AD` still gives AA, AB, AC, AD. Saved venues read their rows again, so nothing needs saving again.

### Added (days and sessions)
- **Days and sessions** (the Schedule feature pack, now built): an event gets one **day** for each of its dates (up to 31; they follow the event's dates; a day with sessions or check-ins is kept), each with its own name, hours and an optional **limit**. **Rooms** and **sessions** (title, time, room, speakers, description, online link) on those days; a session can **limit its seats**, and people with a confirmed pass reserve seats there for themselves and their guests (`Services\EventSchedule`, forms in `Support\ScheduleForms`, generic tables `event-days`, `event-rooms`, `event-sessions`, page *Days and sessions* in the event's links). **Which days will you come?** (`events.ask_days`): the registration form (free and paid) asks for the days, a full day can't be chosen, and people can change their days later (`registrations.days`, null = every day). The event page and the public page show the schedule by day; the event page has *My schedule*, *Reserve* / *Give back* and *Change days*. **Check-in** chooses where: a day's entrance (once per day; a note when the person didn't choose that day) or a limited session's own door (only those with seats); undo and counts follow the place. The attendee summary and the CSV show the chosen days. API: `schedule` on `GET /public/events/{uid}`, `POST /me/events/{uid}/sessions/{session}/reserve` and `…/cancel`, `PUT /me/events/{uid}/days`; `days` and `my_schedule` on `/me/registrations/{uid}`. New tables `event_days`, `event_rooms`, `event_sessions`, `event_session_reservations`, `event_day_checkins`, columns `events.ask_days`, `event_registrations.days` (migration `2026_12_12_000002`, adds only). Run `php artisan event:seed` for the forms and tables.

### Added (venues, seating, screens, early bird)
- **Venue and seating** (feature pack, now built): **Manage events → Venues** saves a venue once with its **zones**, front first: *numbered* (rows and seats, written as `A-C: 10`, one line per group of rows; an aisle after some seat numbers; seats nobody can choose, e.g. `A1, B3-B5`) or *open* (so many people, no numbers: a lawn, standing). A zone can have its own entrance ("Gate 2"). An event with the pack ticked chooses a venue (Features step) and gives each ticket its zone (Tickets step): **a seat in a zone is that zone's ticket**, so choosing a seat is choosing the ticket and its price. A zone with people's seats can't be removed, change kind or lose taken seats; once people have seats the event's venue stays. New tables `event_venues`, `event_venue_zones`, `event_places`, column `events.venue_id` (migration `2026_12_11_000001`, adds only). Generic table `event-venues`, form `event-venue`, menu *Venues*. `Services\EventVenues`, `Services\EventSeating`, `Support\SeatLayout`, `Support\Seat`.
- **People choose their seats in the apps** (`GET /api/event/v1/public/events/{uid}/seats`: each zone with its gate, tickets, places left and, numbered, its rows with the seats taken or kept back, the viewer's own under `mine`; `POST /api/event/v1/me/events/{uid}/seats/hold` keeps chosen seats for 10 minutes while the form is filled in; `quote` and `register` take `seats: [keys]`). The registration form has a *Seats* section where the apps draw the map. **Without choosing** (the website's form, or seats left empty) everyone gets the best seats left in their ticket's zone, side by side where possible (no aisle between). Changing a registration keeps each person's seat when it still fits their ticket; cancelling, deleting the account, or moving someone online frees it. The event API says `seating` and the venue; a registration's people carry `seat` ("Stalls A12") and `gate`; the website's event page shows *Your seats*; check-in shows the seats; **Seats** (an event's links) is the organisers' seat map with who sits where.
- **Screens** (feature pack, now built): **a screen for the hall** at `/screen/{key}` (no sign-in, a long random address; *Make a new address* stops the old one). It goes round the organisers' **slides** and the **live feedback wall** (comments people chose to show, newest first, with their name unless they gave feedback anonymously), with the **rating so far** and a **QR code to give feedback**; it asks for what is new every 15 seconds and keeps showing the last if the network drops. The feedback form asks *Show my comment on the screen at the event* only with the pack and the wall on. Organisers approve each comment first (the default) or let them go straight on, and can hide any (*Screen and feedback wall*: settings form `event-screen`, generic table `event-wall`, form `event-wall-post`). New columns `events.screen_key`, `events.screen`, `event_feedback_responses.wall`, `wall_status` (migration `2026_12_12_000001`, adds only). `Support\EventScreens`.
- **Early-bird ticket prices that change by themselves** (commerce price phases): a ticket can be cheaper until a date and time, for the first so many, or both, whichever ends first. The event page, the API (`price`, `regular_price`, `price_note`: "Early bird until 20 Dec, then ₹600"), the total and the order lines ("Standard · Early bird") show it; an order made before keeps its price, also when the registration is changed later. Needs commerce with `Support\EarlyBird`.
- **Online payments are held until the event is over** (`Support\EventMoneyHold`, payment's `MoneyHold`): money paid online for an event can be withdrawn only after the event ends (and payment's usual wait after that), so a cancelled event can still be refunded from it; a cancelled event's money stays held, and moving the event moves the hold. Needs payment with `Contracts\MoneyHold` (used only when installed).

### Changed
- **Event, registration and feedback uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place. The event and registration uids in paid orders' lines (commerce `order_lines.meta`) are converted with them. **Check-in takes old passes**: a QR code with an old ULID (e.g. a pass saved on a phone before the update) is found by its new uid.
- **The donation on the registration form stands out**: its section ("Support {organisation}") is marked `highlight`, drawn as a tinted panel with a heart (user-interface, the apps).

### Added
- **Free passes and discount codes** (Manage events → a paid event → *Free passes and codes*): a code gives a free pass, a percent off or an amount off each ticket; for one ticket or all of them, with limits on uses (in all, per person) and a last date, and it can be switched off. The registration form asks for a code only when the event has one; the total shows what it takes off, or why it can't be used. A free pass is confirmed at once. Attendees and the CSV show the code used. Codes are commerce discounts kept for the event (`Services\EventCodes`). Run `php artisan event:seed`.
- **Event setup in steps** (create and edit): **Basics** (event, when and where, page look) · **Tickets** (registration, tickets, feedback) · **Review and publish** (a summary of each step with Edit, then who can see it and the status; a new event starts as a draft). Needs user-interface 2.11 (`"layout": "steps"`). Run `php artisan event:seed` to update the form.
- **Feature packs** (`Support\EventFeatures`, `events.features`): Core is always on; the packs (Schedule, Venue and seating, Sponsors and stalls, On-site tools, Screens, Engagement, Online, Merchandise, Stay) can't be switched on until each is built; until the first one is, event setup has no Features step. `EventFeatures::on($event, 'schedule')` is the one check for a pack's steps, tabs and page sections. Events made before have no packs (Core only) and work as before; a migration adds the nullable column, no data changed.
- Deleting or merging accounts (foundation `AccountLifecycle`, `Support\AccountData`): a registration for an event not over yet that is paid, waiting for payment or whose payment is being checked holds the deletion up; a deleted account's registrations stay as "Deleted user" (no email, mobile, note or history, guests' names blanked, tickets and meals kept), the ones still to come cancelled, its feedback anonymous; merging moves registrations and feedback, and where both accounts were registered for one event both are kept and their notes tell the organiser they are the same person.
- **Filters and sort for the public events list** (the apps' and the website's filter sheet): `GET /api/event/v1/public/events` also takes `from`/`to` (a date range, in `tz` or the viewer's zone), `type`, `city` and `organisation` (one value, a list, or `a,b`), `available=1` (can still register: open and not full) and `sort` (`soonest`, `popular`, `newest`). The new `GET .../public/events/facets`, with the same filters, gives each section (when, price, how, type, city, organiser, availability) with its options and how many events each would show, each counted with every filter but its own, and the total. `PublicEvents::filtered()` and `::facets()`.
- **An event's city** (new column `events.city`, optional, migration `2026_12_09_000001`): in the event form for in person and hybrid events ("People can find the event by its city"); cleared when the event becomes online. Events made before have none until the organiser adds it.
- **Setting `public_pages`** (on by default): off, the attendee pages (`/e/{uid}`, `/explore/events`, `/events/…`: register, change, feedback) go to the public site (foundation `public_site_url`) at the same path; managing events stays. Attendee links in emails, the API (`register_url`), the feedback QR poster and Manage's *Event page* / *Public page* buttons point to the public site. Needs foundation 2.6.
- **The registrant's own actions from the apps** (`/api/event/v1/me/events/{uid}/…`, Bearer token), the event page's buttons: `cancel`; `change` (GET the form, POST it: paid, before going on to pay, change who comes on the same order); `details` (GET / PUT: correct names, mobiles, meals until registration closes); `feedback` (GET the event's questions or why not, POST the answers). The registration in `/me/registrations/{uid}` says which are possible (`actions`: `may_cancel`, `may_change`, `may_edit`, `feedback.open` / `reason`; `Support\RegistrationActions`). `EventForms::feedback()` builds the feedback form without saving it.
- **Check-in at the entrance** (website, for the event's organisers): *Attendees → Check-in* opens a page that reads the passes' QR with the phone's camera (the browser's own reader, or jsQR where it has none), or takes the code typed in. A confirmed registration is checked in once (scanning it again says when); it shows the name and how many people the pass is for, with **Undo**, and the count of people in so far (guests included, confirmed only). A pass waiting to pay, being checked, cancelled, or for another event is turned away with the reason. Routes `events.manage.check-in`, `.check-in.store`, `.check-in.undo` (JSON).
- **Register from the apps** (Bearer token): `GET /api/event/v1/me/events/{uid}/registration` gives the registration form (the website's own form schema: free, or the paid form with tickets, guests and meals) and its prefill, or why the person can't register; `POST .../quote` totals a paid form; `POST .../register` registers, answering the registration and, for a paid event, the order to pay. Errors come back under the form's fields (`guests.0.name`). `EventForms::paidPrefill()` (moved from the controller) fills it the same way for both.
- **An unpaid registration says "Pay now", not "You're going"**: event cards (public events API, `/explore/events`) carry `registration_status` (registered, awaiting_payment, payment_under_review, or null) and `to_pay`; `registered` still means any active registration. The website's banner button reads *Pay now* / *Payment being checked* / *You're going*, and a card shows a *Pay now* tag instead of *Going* while it waits to pay. One event (`/public/events/{uid}`) also gives `my_registration_uid`, so an app can open the pass or the payment. `PublicEvents::card()` takes event id => status (a plain list of ids still works).
- **My events API for the apps** (`/api/event/v1/me/registrations`, Bearer token): the person's registrations, `when=upcoming` (still on, soonest first; only those holding places) or `when=past`; one with everyone in it, the join link (only once confirmed, only for those joining online) and directions. Each has where it stands, its event as a card, the pass code for its QR, and its order (`order_uid`) when it's paid. See `docs/developer/api.md` (new: the event API).
- **Explore events** (`/explore/events`, no sign-in) and the public events API (`GET /api/event/v1/public/events`, `.../events/{uid}`) for the website and the apps: public events for everyone; members-only events only for that organisation's members; search, Upcoming/Past, In person/Online, Free/Paid, "Load more". A custom page (not the generic table), the first page in the HTML. With the organisation module's `/explore/communities`, an Events | Communities switch.
- **Explore events is an events home page** (for a site with not many events, so no categories): a featured banner with the next few events (swipe, arrows, dots; it moves on by itself, but not under the pointer or with reduced motion), then rows of poster cards: *This week*, *From your communities* (signed in), *Communities to join* (organisation module's public list, when installed) and *Past events*, each only when it has something; then *All events*, the grid with the search (now in the header) and filters. With a search or a filter in the address only the grid is shown. Cards are posters (the cover, or the event's colours with its title large) with a date badge.
- **Cards are one card each** (picture, then time, title and place, then the price with an arrow at the foot); an event without a cover shows its colours, a large faded icon and the organiser. **All events is one row** (arrows; more come when it is scrolled near the end). **On a phone every event row shows one card in the middle**, lifted by a soft shadow, with the ones beside it smaller (they grow and shrink smoothly as it is swiped) and a gap between; three cards are in view, and the row **goes round** (after the last card the first comes again; not on All events while it has more pages). A tap on a side card brings it to the middle.
- **Public events API: `when=week`** (the next 7 days) and **`mine=1`** (only the viewer's organisations; nothing when signed out).
- **Price on a card**: the cheapest *paid* ticket. A free ticket (e.g. children) no longer makes a ₹600 event read "From ₹0"; one price reads "₹600", several "From ₹500".

### Fixed
- **On the website, a registration refused by commerce says which field is wrong** (a code, a sold-out ticket), as the apps already did; it only showed the message.
- **A new event starts with registration open.** The *Registration open* box was unticked in the new-event form, so an event could be published with registration closed without the organiser noticing. Events already saved keep what they have. Run `php artisan event:seed` to update the form.
- **The registration form's mobile is prefilled right**: the country code and the number apart (it put the whole stored `+919800000001` in *Mobile* next to a fixed +91), and only when the number is the person's own: verified (they signed in with it by code) or saved by them in Settings (foundation `PersonPhone`); a number an admin typed is left for them to type. Needs foundation 2.5.

## [1.9.2] – 2026-12-02

### Fixed
- **Attendees: every column sorts** (name, order, people, total, status, when; Meals has no sort), and Shift-click sorts by several. Before, the list ignored the header click.
- **Events: When, Organisation, Status and Registered sort too** (only the title did).
- **Attendees page no longer wider than the screen**: the side panel's close button, search box and Download CSV are in view again.

## [1.9.1] – 2026-12-01

### Fixed
- **Name is prefilled only when it's a real name**: an account made with a sign-in code gets a name guessed from its email (`pritam@…` → *Pritam*) or phone (*User 0001*); the registration form now leaves *Name* empty for such an account, so the person types their real name (a name they typed, or from Google, is still filled in). Needs foundation 2.4 (`PersonName`).
- **The registration total follows every tap on an amount, on phones too**: tapping a suggested donation amount (e.g. ₹1,000) in the registration or change form sometimes left the total unchanged on a phone (a tap on the button's label didn't always count as a change, and coming back with the phone's back button kept the old picks without working the total out again). The total now updates on any tap on an amount and again when the page is shown again.

## [1.9.0] – 2026-12-01

### Changed (event times in UTC)
- **An event's start, end and registration closing are stored in UTC**, like every other time. The organiser types them in their own time zone (the form shows them back that way); everyone sees them in theirs (6:00 PM in India is 12:30 PM in London). Rules (registration closed, event over) now compare like with like, so they are exact.
- **Events made before**: a new column `times_utc` marks them as not yet converted (they still show correctly meanwhile, read in `display_timezone`). Convert them once with **`php artisan event:times-to-utc Asia/Kolkata`** (the zone they were typed in; `--dry-run` first to see the list). It also moves their tickets' *on sale until*, and skips events already converted, so it is safe to run again.
- **Emails** show the event's start in the recipient's time zone and format (their choice, else their device at their last sign-in), with the zone, e.g. *Sun, 3 Jan 2027 · 6:00 PM IST*.
- Ticket products take the event's dates as the organiser sees them.

### Changed
- **Visitors see the event in their own time zone and format from the first page**: on the public event page and the organisation page's events, times are `<time>` tags that user-interface's local-time script (added to every page) shows in the browser's own zone (6:00 PM IST for a visitor in India, 12:30 PM GMT in London) before the server knows them.
- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): Registered on (the registration card, the registrations list, CSV exports), a registration's change history, feedback times in the CSV. The event's start, end and registration closing too (see above). Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [1.8.0] – 2026-12-01

### Added
- **The public event page shows who is interested**: *19 going · 7 interested*. *Going*: approved registrations; *interested*: paid, payment still being checked (not yet approved). Guests included; not yet paid and cancelled are in neither. Only numbers, no names. New setting **`interested_word`** (default *interested*).

## [1.7.0] – 2026-11-30

### Changed
- **The selected pass on the registration form, in three lines**: *Selected Pass: Alumnus pass with membership — ₹600* / *This pass includes your membership, valid from 1 January 2027 to 31 December 2027.* / *Already paid for your 2027 membership? You will be issued the event pass at no additional membership charge.* (full dates from the membership product; the pass word from the setting).

### Added (the organisation's public page)
- **Events on the organisation's public page** (organisation `PublicPage`, when installed): its public events coming up (date, venue or online, *Get tickets* / *Register*, linking to each public event page), and its past ones, in two tabs, *Upcoming* and *Past* (up to 6 each; always both tabs, an empty one says so; Upcoming opens first, else Past). Members-only, draft and cancelled events stay off.

### Added
- **"Registration changed" email** (`event.registration.updated`, editable per organisation under Notifications): after *Change registration*, the person gets the new total, what changed (*Added Bina*), the previous amount and the pay link, so they don't go by the amount in the first email. Nothing left to pay: the usual *confirmed* email instead. *Edit details* still sends nothing (small corrections).

### Changed
- The email previews' sample data is generic (*Riverside Alumni Association*), not one app's.

## [1.6.0] – 2026-11-30

### Changed (the donation asks nicely)
- **The donation section invites a gift**: *Support {organisation}* with the donation product's *Why give* message; the product's suggested amounts as buttons (one marked *Suggested*), *Other amount* (then the amount box); nothing picked beforehand, and a plain *No thanks* appears once an amount is picked, to un-pick it. The live total shows *Your donation* with a thank-you. Without suggested amounts the form keeps the single amount box. New form field `donation_choice` (an amount, `other` or `none`); a donation already given shows as its choice in *Change registration*. Requires commerce `^2.1` (`Product::suggestedAmounts()`) and user-interface `^2.5` (radio `"display": "buttons"`).

### Fixed
- **"Cancel my registration" matches the buttons above it** (Pay now, Change registration, Edit details): full width, small, a red outline; no longer a large blue button on the right with the developers' form-schema note under it.
- The feedback poster's QR code loads the library from the app (user-interface), not an outside CDN.

### Added (change the registration before paying)
- **Change registration** (event page; the pay page links to it): until the registrant continues to payment, the registration form opens filled in (form `event-paid-change-{uid}`): add or remove guests, change anyone; the same order at today's prices (its number and pay link stay); places checked with its own places counted free; a full event still lets them remove people. Kept in the history (*Added Bina; Total: ₹1,200.00 → ₹1,800.00*).
- **Once they continue to payment** the registration stays as it is, and they can't cancel it themselves (they may have paid by UPI already). **Unlock for changes** on the admin's registration page (form `event-registration-admin-unlock`) while no payment details were sent.
- Requires commerce `^2.1`.

### Changed (mobile numbers)
- **Mobile numbers are checked for their country** (foundation's `MobileNumber`): you, each guest, Add attendee and the edit form. An Indian number needs 10 digits starting 6–9, a UAE one a mobile (not a landline), and so on for every country. Kept tidied: `+91 98000 00001`. Numbers already saved are not changed.
- **Every country's code** in the Country code list (India first, then the usual ones), instead of 24. `EventRegistration::PHONE_CODES` stays for code using it (deprecated).
- **A guest's "Joining as a member?" says who should tick it**: *Click Yes if this guest is also an alumnus.* (the app's member label).
- Requires foundation `^2.2`.

### Changed (in person and online: each guest chooses)
- **Each guest says how they attend** (*Attending: In person / Online* on their card); the registrant answers at the top. A person's meal is asked only when they come in person, and each gets the passes for their own way (the total follows).
- Places count only those coming in person; meals and the veg / non-veg counts too. New column `online_people` (migration `2026_11_30_000011_add_online_people_to_event_registrations`, a column only); registrations made before count everyone the registrant's way.
- The registrant gets the online link when anyone in the registration joins online (*N joining online*); a registration with people coming in person also gets the usual confirmation.
- The attendees list shows *In person*, *Online* or *2 in person · 1 online*; the card and the CSV show each person's own way.
- The edit form lets the registrant and each guest switch, each when their pass is for both ways; the history says who switched.

### Added (your word for "ticket")
- **Settings `ticket_word` / `ticket_word_plural`** (default *ticket* / *tickets*): what people get for an event, in the app's own word, e.g. *pass* / *passes*. Every text people read uses it: the event and registration forms (labels, help, buttons), the event pages (*Passes available*, *Get passes*, *Only 3 passes left*), messages (*Choose one of this event's passes.*), the attendees CSV column and the registration card. Ids, field names and stored data stay *ticket*. `EventWords::t()` puts the word into a text, keeping its capital.
- The ticket name's example is now *e.g. Standard*.

### Added (in person and online events)
- **Where: In person and online** (`location_type` `hybrid`): the venue, address, map and the online link together.
- **How will you attend? In person / Online** first on the registration form (and the add-attendee form), once per registration: the guests attend the same way. Kept as `attend_mode` (migration `2026_11_30_000010_add_attend_mode_to_event_registrations`, a column only).
- **Meals only for those coming in person**: the meal question (yours and each guest's) shows after *In person*; online people have none, so the veg / non-veg counts stay the caterer's. An online-only event no longer asks for meals.
- **Places are the venue's**: the places limit counts only those coming in person; a full venue still leaves joining online (*No places are left in person (you can still join online)*).
- **Tickets for one way of attending** (optional): each ticket's *For: In person or online / In person / Online* (default both). Same price for everyone: leave it. A different online price: add e.g. an *Online pass* for Online; people get the tickets for how they attend (the bundles follow their tickets), and the total on the form follows.
- **The online link only for those joining online**: once confirmed (paid, or nothing to pay) they get the email *Joining online: the link* (new template `event.online.join`) and see it on the event page; others don't, and the public page never shows it.
- **Switching** in the edit form (registrant until registration closes, admins any time): only when everyone's ticket is for both ways (the price stays the same) and, to come in person, places are left; kept in the edit history; switching to online when confirmed sends the link.
- The attendees list shows *In person* / *Online* per registration and *X in person · Y online*; the CSV has an *Attending* column; the registration card shows it.

### Changed (guests on the registration form)
- **Each guest: name and relation required** (*Relation to you*: spouse, child, parent, brother / sister, other relative, friend, colleague, other). Kept with the person, shown on the registration card, in the attendees CSV (*Relation*) and on the order line; editable with the other details (and in the edit history).
- **A guest's email and mobile are optional**, needed only for a guest joining as a member (the membership is theirs); before, every adult guest needed a mobile. The form shows their star only after *Joining as a member?* is ticked (user-interface `requiredWhen`); the server checks the same.

## [1.2.0] - 2026-11-27

### Added (emails, with iquesters/notifications)
- **The person registering gets an email**: *registration received* with the amount and the pay link when payment is due, or *registration confirmed* when there is nothing to pay. Declared by `EventNotifications`, sent by the notifications module (templates editable per organisation). Without that module nothing is sent (`suggest`).

### Added (correcting a registration)
- **Edit details** on the event page: the person registering corrects names, mobile numbers, gender, meals and members' details (e.g. their batch) of themselves and their guests, **until registration closes** (form schema `event-registration-edit-{event uid}`, `PUT /events/{uid}/registration`).
- **Admins correct any registration at any time** from its page (*Correct the details*, also linked from the Attendees side panel; form schema `event-registration-admin-edit-{event uid}`, `PUT /events/manage/registrations/{uid}`).
- **Locked**: tickets, adult or child, membership, the number of guests and a member's email (the membership is theirs). They show read-only; to change them, cancel and register again (unpaid) or use *Add attendee*.
- **History**: each correction is kept (`edit_history`: when, who, admin or not, what changed, e.g. *Guest 1 meal: Veg → Non-veg*) and shown on the registration. Meal counts follow. An unpaid order's lines follow too, so a membership is made with the corrected name and details.
- Each person keeps what they entered for the membership details (`member_input`), to show it again.
- Migration `2026_11_30_000008_add_edit_history_to_event_registrations` (adds a column).

### Changed (the public event page)
- **No ticket names or prices before signing in**: the Registration card says only *Tickets available*, *Only N tickets left* (when every ticket is limited and 10 or fewer are left) or *Sold out*, and *Sign in to see the tickets and prices…*. The prices show on the event page after signing in.
- **Share instead of Sign in** in the header: the phone's share sheet, else *Link copied* (the button under the details already leads to sign-in and the form).
- **The map pins the place of the Google Maps link**: a short share link (`maps.app.goo.gl/…`) is followed once (remembered) to its place and coordinates. Before, the map searched the typed venue and address, which Google could match to another place.
- **The app's tab icon** on the public page and the QR poster (they had none, so browsers showed a default).

### Fixed
- **Requires `iquesters/user-interface` ^2.2 and `iquesters/organisation` ^2.2**: the attendees page uses user-interface's table partial (`components.table`, new in 2.2) and the public page uses `OrganisationContext::rememberVisit()` (new in organisation 2.2); with ^2.1 older versions could be installed and those pages would fail.

## [1.1.0] – 2026-11-27

_Also covers 1.0.0, which was tagged without its own heading._

### Database
- **One migration for this release** (`2026_11_30_000003_add_paid_registration_to_events`): events get `location_type`, `cover_image`, `theme`, `maps_url`, `is_paid`, `paid_settings`; registrations get the order, the registrant's details, head counts, meals, donation, people, source and terms. Each column is added only when missing, so it is safe on live data. The unused per-device banner and order-prefix columns are no longer made.

### Changed (the registration form)
- **Attendees on the generic table** (table schema `event-attendees`, made and kept up to date by `EventTables::ensureAttendees()`; the page gives it the event's rows with `data-data-url`): each row a card (record component `event.attendee`) with a **coloured status badge** (yellow *Awaiting payment*, blue *Payment under review*, green *Confirmed*, grey *Cancelled*), *Added by admin*, the order and total, people, meals, donation; search; the side panel shows the registration (people, tickets, each member's details, the pay link) and, while it can be cancelled, the **Cancel** form (form schema). The totals, *Add attendee* and *Download CSV* stay above it. Endpoints: `/events/manage/{uid}/attendees/data`, `…/data/{registration}`, `/events/manage/registrations/{uid}/summary`.
- **Each member's details in the registration** (e.g. *ISC 2005*) under their name.
- **Fixed: the Attendees page failed** (*Missing parameter organisationUid*) for an organisation with its own terms page: the event was loaded with its organisation's id and name only, so the form's terms links had no uid. The organisation's uid is loaded now.
- **Fixed: the membership details were dropped** (*Studied up to*, *Year of passing*): the form's rules didn't list the membership module's fields, so validation removed them and registering failed with *Add what you completed at this school…* even when filled in. They're now passed on (registrant and guests). Test with a membership module plugged in.
- **The donation follows the donation product's limits**: at least its minimum (₹1 when none is set) and at most its maximum, in the form (min/max, *₹100 to ₹5,000; leave empty for none*) and on the server (*A donation is ₹100 to ₹5,000*). No negative or zero donations.
- **One price line per ticket**: the ticket list (event page and public page) no longer shows the membership bundle as a second ₹600 line. It shows as a note on its ticket: *Membership 2027 included when you join {organisation}* when it costs the same, else *With Membership 2027: ₹900*. Shown only when the event's registration includes membership.
- **The total before the terms**: a *Total* section above the Agreement lists each person with their ticket and price, the donation and the total. It updates as the form is filled in, from `POST /events/{uid}/pay-quote` (`EventPaidRegistrar::quote`, the same ticket rules as the order).
- **Plain words**: each guest is asked *Joining as a member?* with **Yes / No** buttons (No to start; a note says Yes makes them a member of the organisation), shown for adults only. The question was *{Member label} of {organisation}?*.
- **Guests as cards** (*Guest 1*, *Guest 2*…), each starting as *Adult* with *+91*.
- **An adult guest's mobile is required** (a child's isn't asked).
- **A member is an adult**: after *Joining as a member?* Yes, *Adult or child* no longer offers *Child*; the server also refuses a child member.

### Added (the event page's look)
- **A public event page like an invitation** (`/e/{uid}`): the cover on the left with *Hosted by* (the organisation's logo and name, linked to its public page) and how many are going; on the right the title, a calendar tile with the date and times, the place (or *Online*), a **Registration** card (the tickets with prices and what's included, places left, *Get tickets* / *Register*, when registration closes), *About* and the location. A limited ticket shows how many are left (*Sold out* at 0). The page is tinted with the event's colour; shared links show the cover and the title (Open Graph).
- **Page look** on the event form: **Cover image** (one image, square works best) and **Colour** (a colour picker: any colour; the page derives a deeper shade for its gradients). Without a cover, one is drawn in the colour with the title and the date. *Remove the current cover image* shows only when there is one. Columns `cover_image`, `theme`. The per-device banners are gone.
- **Google Maps link** (in-person events, optional; column `maps_url`): the public page shows the map (centred on the link's place or coordinates, else the venue) and *Open in Maps* only when it is given.
- **From the public page straight to the form**: *Get tickets* / *Register* / *Sign in* lead, after signing in or signing up, to the event page scrolled to its registration form (`?register=1`). The public page remembers the event's organisation, so the membership page then has it chosen.
- **No ticket to pick**: each ticket says *who it's for* (Adults, Children up to the event's age, Everyone) and the event sets the child age (e.g. 5). The registration picks each person's ticket from *adult or child* and *member*: a member (adult) gets a bundle with one of their tickets and a membership (made in commerce) unless they already have that membership; others their only ticket. A *Ticket* field shows only when an event really has a choice (and always for admins).
- **"Registration includes membership of the organisation"** (per event, Tickets section): only then registering is also joining (the ticket includes the membership bundle, the membership details are asked, guests are asked whether they're members). Unticked: a plain ticketed event. The form states the registrant's ticket and price (*Your ticket: … · ₹600*) instead of a Ticket list, which shows only when there's a real choice.
- **The person registering joins**: no "member" question for them; on an event that sells a membership they get it with their ticket and are asked the membership details directly. Guests are asked. (Forms also rebuild when a bundle's items change.)
- **"{Member label} of {organisation}?"** for each guest (e.g. *Alumnus of TTV?*); a member is asked the membership module's details (community: what they completed at the school, the year, the class left after), shown only when ticked and prefilled from the registrant's member record. Plug-in point: `Contracts\MembershipDetails` (bound by community). The details travel with the membership line.
- **Mobile numbers with a country code** (default India +91), for the registrant and guests; kept as `+91 98000 00001`.
- **The registration form follows the organisation's products**: saving a product (e.g. a donation or a bundle made after the event) rebuilds its paid events' forms. *Register below* is gone (the form is right there).
- **"Ask for a donation"** on the event (Tickets section): only then the registration form has an optional donation, paid with the tickets. If the organisation has no donation product, saving makes one (*Donation*, the giver chooses the amount, at least 1; the organisation's, reused by its other events). An event that doesn't ask still offers it when the organisation's donation is set to *Offer with every paid order* (commerce).
- **Public addresses use the uid** (`/e/{uid}`), which never changes; an old address by name (`/e/{slug}`) redirects there (301).

### Added (step 3: paid registration; needs iquesters/commerce 2.x, and iquesters/payment for the pay page)
- **Free or paid**: a free event needs nothing more. *Registration is paid* shows the **Tickets** (only then), the event's own: each with a name, a price (0 for free), how many can be sold (shows *No limit* when empty), what's included (e.g. Lunch, T-shirt) and *only admins can give it* (crew, invited guests).
- **Tickets are commerce products** (`EventProducts`, type `ticket`, linked to the event; admin-only ones private). On sale until registration closes; saving again updates them; a ticket removed from the event goes off sale (orders keep their prices). **Combinations are made in commerce**: a bundle that contains one of the event's tickets (e.g. *Pass with membership* = the event's Pass + a membership) is offered at registration next to the tickets. A **donation** is offered when the organisation has a donation product in commerce. **Order numbers** come from commerce (`order_reference_prefix`). Approving memberships on payment is community's setting. The event makes no membership, bundle or donation products and has no field for them.
- **The registration form** of a paid event (form schema `event-paid-registration-{uid}`): name, mobile, email, gender, meal and **ticket**; **guests**, each with name, gender, adult or child, meal, **ticket**, email and mobile; donation (when offered); the organisation's Terms and Privacy policy (required). A ticket containing a membership needs that person's email and isn't for someone who already paid that membership. **Continue to payment** makes one commerce order, a line per person for their ticket (a bundle expands into its items), then the pay page (payment module) and back to the event.
- **Where**: *In person* (venue and address, the venue required) or *Online* (the link, required); only the fields for the choice show, and the others aren't kept. New column `location_type` (existing events with only a link become online). **Places**: *Limit the number of places* then *How many places* (no more "leave empty for unlimited").
- **Registration statuses** follow the order: *Awaiting payment* → *Payment under review* → *Confirmed* (paid), back to awaiting payment when a payment is rejected, *Cancelled* with the order. Places count every registration that isn't cancelled. Cancelling an unpaid registration cancels its order.
- **Attendees** (paid events): confirmed people, adults / children, veg / non-veg, the amount paid; each registration's people, order and pay link (`/events/manage/registrations/{uid}`), and Cancel for unpaid ones (form `event-registration-admin-cancel`). **Add attendee** (form `event-add-attendee-{uid}`): crew and invited guests free, or someone paying at the desk (record the cash in Payments). **CSV**: one row per person (reference, status, gender, age, meal, alumnus, contact).
- **After registration closes**, a paid event's pages offer *Become a member* (the membership page with the organisation chosen).

### Fixed
- **The attendee feedback page uses the full content width** like every other page.

### Changed (every form is a form schema)
- **Manage events is the generic table** (`event-manage-table`, table and split modes): rows from `GET /events/manage/data` (limited to the organisations managed), **New event** and the record use the **`event-details`** form schema (JSON to `POST /events/manage`, `PUT /events/manage/{uid}`), plus a links section (attendees, feedback, pages). `/events/manage` and `/events/manage/{uid}/edit` redirect to the table.
- **Register / cancel** use the `event-registration` and `event-registration-cancel` form schemas (JSON).
- **Feedback questions** use the `event-feedback-questions` form schema (a repeater; rows keep their id) and `event-feedback-preset`.
- **The attendee feedback form** is a form schema per event (`event-feedback-{uid}`), rebuilt from its questions (ratings as 1–5 star choices); answers post JSON, errors show under each question.
- `event:seed` creates the table and the forms. The old hand-written pages are gone.

### Added (step 2: feedback and ratings)
- **Feedback per event** (switch "Ask attendees for feedback" on the event; optional "may stay anonymous"): it opens when the event starts, for people registered for it, one response each.
- **Questions** (`event_feedback_questions`): rating (1–5 stars), yes / no, or text; required or not. Switching feedback on starts from the event type's set (`FeedbackPresets`: reunion / meet-up, seminar / workshop, sports / cultural, general); admins edit, reorder and remove them, or reload the set.
- **Answers** (`event_feedback_responses`, `event_feedback_answers`); `EventFeedback` checks who may answer and the answers (required, ratings 1–5), saves them, and builds the results.
- **Results** for the event's admins: overall rating, per question the average and the spread of 1–5 stars, yes / no counts, comments (names hidden for anonymous answers); **CSV** download (one row per response).
- **QR poster:** a printable A4 page (print or save as PDF) whose QR code opens the feedback form; drawn in the browser with qrcodejs, no server package.
- **Event page:** "Give feedback" for attendees once it has started; the average rating and how many responded once it is over.

### Added (step 1: events and registration)
- **Events** of an organisation (`events`, model `Event`): title, type, description, start and end, venue, address, online link.
  - **Status:** draft (admins only), published, cancelled; "Past" is worked out from the dates.
  - **Visibility:** members of the organisation, or public.
  - **Registration:** open or closed, places (empty: no limit), a deadline.
- **Manage events** (`/events/manage`, `ensure.event.manager`): super-admins and organisation admins, each limited to their organisations (organisation module's `OrganisationAccess`). Create, edit, publish or cancel; **attendees** list and **CSV** download. Another organisation's event answers 404.
- **Events for members** (`/events`, navigation tabs Upcoming / Past): events of their organisations, or of the one they work in (organisation context). The event page shows the details, places left, and **Register** (with guests and a note) or **Cancel**.
- **Registrations** (`event_registrations`, model `EventRegistration`): one per person per event; guests count against the places, which are checked under a row lock; registering after cancelling reuses the registration.
- **Public page** (`/e/{slug}`) for public events: the details and a Register button (sign-in needed). Anyone signed in may register for a public event; members-only events are for members of the organisation.
- **Access:** module for `super-admin`, `admin`, `user`, `member`; "Events" needs `use-events`, "Manage events" `manage-events` (given to `admin`; super-admin has all).
- **Settings** in the DB conf: `event_types`, `public_events`.
