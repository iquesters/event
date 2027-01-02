<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Commerce\Support\EarlyBird;
use Iquesters\Event\Contracts\MembershipDetails;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventVenue;
use Iquesters\Event\Models\EventVenueZone;
use Iquesters\Event\Services\EventCodes;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\PersonPhone;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Organisation\Support\OrganisationPolicies;
use Iquesters\UserInterface\Support\FormSchemaOptions;
use Iquesters\UserInterface\Support\LiveForms;

/**
 * The event module's form schemas (user-interface form engine). The module owns
 * them: event:seed rebuilds the shared ones. The forms of one event (its prices, days,
 * questions) are not saved: live() builds them each time they are opened.
 */
class EventForms
{
    public const DETAILS = 'event-details';

    public const REGISTRATION = 'event-registration';

    public const CANCEL_REGISTRATION = 'event-registration-cancel';

    public const QUESTIONS = 'event-feedback-questions';

    /** How the slug of a feedback form on one page starts; a uid follows (feedbackSlug()). */
    private const FEEDBACK = 'event-feedback-';

    /** Admins: a new feedback form of an event ({uid} = the event), and one that is there. */
    public const FEEDBACK_FORM_ADD = 'event-feedback-form-add';

    public const FEEDBACK_FORM = 'event-feedback-form-edit';

    /** Admins: one feedback someone gave. */
    public const FEEDBACK_RESPONSE = 'event-feedback-response';

    public const QUESTIONS_PRESET = 'event-feedback-preset';

    public const ADMIN_CANCEL_REGISTRATION = 'event-registration-admin-cancel';

    /** Admins: let a registrant who went on to pay (no payment details sent) change who comes again. */
    public const UNLOCK_REGISTRATION = 'event-registration-admin-unlock';

    /** Admins: send the reminder to everyone registered ({uid} = the event; Support\EventReminder). */
    public const SEND_REMINDER = 'event-send-reminder';

    /** Admins: write to everyone registered or to some of them ({uid} = the event; Support\EventMessage). */
    public const MESSAGE = 'event-message';

    /** Admins: a new code (free pass, money off) of a paid event ({uid} = the event). */
    public const CODE_ADD = 'event-code-add';

    /** Admins: change a code ({uid} = the code). */
    public const CODE = 'event-code';

    /** Admins: a saved venue with its zones and seats (create, and {uid} = the venue). */
    public const VENUE = 'event-venue';

    /** The event page's ready colours (Page look), the picker beside them for any other. */
    public const THEME_SWATCHES = ['#9955BB', '#4f46e5', '#0284c7', '#059669', '#d97706', '#e11d48', '#db2777', '#7c3aed', '#334155', '#0f766e'];

    /** Admins: an event's screen (slides, the live feedback wall) ({uid} = the event). */
    public const SCREEN = 'event-screen';

    /** Admins: show or hide one feedback on the wall ({uid} = the feedback). */
    public const WALL_POST = 'event-wall-post';

    /** Admins: add someone to an event's crew ({uid} = the event), and change what they do ({uid} = the crew member). */
    public const CREW_ADD = 'event-crew-add';

    public const CREW = 'event-crew-edit';

    /** The paid registration form of one event: event-paid-registration-{uid}. */
    public static function paidRegistrationSlug(Event $event): string
    {
        return 'event-paid-registration-'.strtolower($event->uid);
    }

    /** Before going on to pay, the registrant changes who comes: event-paid-change-{uid}. */
    public static function paidChangeSlug(Event $event): string
    {
        return 'event-paid-change-'.strtolower($event->uid);
    }

    /** Admins add an attendee (crew, invited guests, people paying at the desk): event-add-attendee-{uid}. */
    public static function addAttendeeSlug(Event $event): string
    {
        return 'event-add-attendee-'.strtolower($event->uid);
    }

    /** A feedback form on one page: event-feedback-{uid}, the form's own or the event's (its first open form). */
    public static function feedbackSlug(Event|EventFeedbackForm $of): string
    {
        return self::FEEDBACK.strtolower($of->uid);
    }

    public static function syncAll(): void
    {
        self::upsert(self::DETAILS, 'Event', self::details());
        self::upsert(self::REGISTRATION, 'Event registration', self::registration());
        self::upsert(self::CANCEL_REGISTRATION, 'Cancel event registration', self::cancelRegistration());
        self::upsert(self::FEEDBACK_FORM_ADD, 'Add a feedback form', self::feedbackForm(true));
        self::upsert(self::FEEDBACK_FORM, 'Feedback form', self::feedbackForm(false));
        self::upsert(self::FEEDBACK_RESPONSE, 'Feedback given', self::feedbackResponse());
        self::upsert(self::QUESTIONS, 'Event feedback questions', self::questions());
        self::upsert(self::QUESTIONS_PRESET, 'Event feedback preset', self::questionsPreset());
        self::upsert(self::CODE_ADD, 'Add a code', self::code(true));
        self::upsert(self::CODE, 'Code', self::code(false));
        self::upsert(self::VENUE, 'Venue', self::venue());
        self::upsert(self::SCREEN, 'Event screen', EventScreens::form());
        self::upsert(self::WALL_POST, 'Feedback on the wall', EventScreens::postForm());
        self::upsert(self::CREW_ADD, 'Add crew', self::crew(true));
        self::upsert(self::CREW, 'Crew member', self::crew(false));
        // Agenda: the organisers' Days and sessions and Run the agenda pages, and the attendees' seat buttons.
        foreach (ScheduleForms::all() as $slug => [$name, $schema]) {
            self::upsert($slug, $name, $schema);
        }
        self::upsert(self::ADMIN_CANCEL_REGISTRATION, 'Cancel a registration (admin)', [
            'endpoint' => '/events/manage/registrations/{uid}/cancel',
            'method' => 'POST',
            'submitButtonLabel' => 'Cancel',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'fields' => [],
        ]);
        self::upsert(self::UNLOCK_REGISTRATION, 'Unlock a registration for changes (admin)', [
            'endpoint' => '/events/manage/registrations/{uid}/unlock',
            'method' => 'POST',
            'submitButtonLabel' => 'Unlock for changes',
            'submittingLabel' => 'Unlocking',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            'fields' => [],
        ]);
        self::upsert(self::SEND_REMINDER, 'Send the reminder of an event (admin)', [
            'endpoint' => '/events/manage/{uid}/reminder',
            'method' => 'POST',
            'submitButtonLabel' => 'Send',
            'submittingLabel' => 'Sending',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'disableSnackbar' => true,
            // When the last one went, as this page shows it: a double click sends once.
            'fields' => [['id' => 'last', 'type' => 'hidden']],
        ]);
        self::upsert(self::MESSAGE, 'Write to the people of an event (admin)', [
            'endpoint' => '/events/manage/{uid}/message',
            'method' => 'POST',
            'submitButtonLabel' => 'Send',
            'submittingLabel' => 'Sending',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                // Who may see them asks for them: this schema is public. The page ticks the first one that is on.
                ['id' => 'by', 'label' => 'Send by', 'type' => 'checkbox', 'required' => true, 'inline' => true, 'size' => 12, 'optionsFrom' => ['url' => '/events/manage/{uid}/message/channels']],
                ['id' => 'to', 'label' => 'Send to', 'type' => 'radio', 'required' => true, 'inline' => true, 'size' => 12, 'options' => [
                    ['value' => EventMessage::TO_ME, 'label' => 'Only me, as a test'],
                    ['value' => EventMessage::TO_EVERYONE, 'label' => 'Everyone registered'],
                    ['value' => EventMessage::TO_CHOSEN, 'label' => 'People I choose'],
                ]],
                ['id' => 'people', 'label' => 'People', 'type' => 'checkbox', 'required' => true, 'searchable' => true, 'size' => 12, 'optionsFrom' => ['url' => '/events/manage/{uid}/message/people'], 'showWhen' => ['field' => 'to', 'equals' => EventMessage::TO_CHOSEN]],
                ['id' => 'subject', 'label' => 'Email subject', 'type' => 'text', 'required' => true, 'maxLength' => 150, 'size' => 12, 'placeholder' => 'e.g. See you tomorrow', 'showWhen' => ['field' => 'by', 'equals' => EventMessage::EMAIL]],
                ['id' => 'message', 'label' => 'Your message', 'type' => 'textarea', 'required' => true, 'rows' => 4, 'maxLength' => EventMessage::MAX, 'size' => 12, 'placeholder' => 'e.g. Be ready for tomorrow! Please bring your pass.', 'helperText' => 'Write *bold* and _italic_ like this. The event\'s name, date and link are always added. WhatsApp takes up to '.EventMessage::SHORT_MAX.' letters and shows your lines as one paragraph.'],
                ['id' => 'preview', 'label' => 'Preview', 'type' => 'preview', 'url' => '/events/manage/{uid}/message/preview', 'size' => 12],
                // When the last one went, as this page shows it: a double click sends once.
                ['id' => 'last', 'type' => 'hidden'],
            ],
        ]);
    }

    /**
     * The forms of one event: how each one's slug starts (its uid follows) => its name and how
     * it is built; null when the event has no such form. Nothing is saved for them: they follow
     * the event's prices, days and questions, and the lists of master data, at once.
     *
     * @return array<string, array{0: string, 1: \Closure(Event): ?array}>
     */
    public static function live(): array
    {
        $paid = fn (\Closure $form) => fn (Event $event) => $event->is_paid ? $form($event) : null;

        return [
            'event-paid-registration-' => ['Registration', $paid(fn (Event $event) => self::paidRegistration($event, false))],
            'event-paid-change-' => ['Change registration', $paid(fn (Event $event) => self::paidChange($event))],
            'event-add-attendee-' => ['Add attendee', $paid(fn (Event $event) => self::paidRegistration($event, true))],
            // Also for an event that is free now: people who registered while it was paid correct theirs.
            'event-registration-edit-' => ['Edit registration', fn (Event $event) => EventRegistrationEditor::form($event, false)],
            'event-registration-admin-edit-' => ['Edit registration (admin)', fn (Event $event) => EventRegistrationEditor::form($event, true)],
            self::REGISTRATION.'-' => ['Registration', fn (Event $event) => self::hasOwnRegistration($event) ? self::registration($event) : null],
            ScheduleForms::MY_DAYS => ['My days', fn (Event $event) => ($days = app(EventSchedule::class)->daysField($event)) ? ScheduleForms::myDays($days) : null],
            self::FEEDBACK => ['Feedback', fn (Event $event) => self::feedback($event)],
        ];
    }

    /** The service provider: tell user-interface how the forms of one event are built. */
    public static function registerLive(): void
    {
        foreach (self::live() as $prefix => [, $build]) {
            LiveForms::register($prefix, function (string $uid) use ($build): ?array {
                $event = Event::query()->with('organisation')->where('uid', $uid)->first();

                return $event ? self::liveSchema($event, $build) : null;
            });
        }
        // Also one feedback form by its own uid: an event can have several.
        LiveForms::register(self::FEEDBACK, function (string $uid): ?array {
            $form = EventFeedbackForm::query()->with('event.organisation')->where('uid', $uid)->first();
            $event = $form?->event ?? Event::query()->with('organisation')->where('uid', $uid)->first();

            return $event ? self::liveSchema($event, fn (Event $event) => self::feedback($event, $form)) : null;
        });
    }

    /** One of live() for an event, with "ticket" in the app's own word (e.g. "Pass"). */
    public static function liveSchema(Event $event, \Closure $build): ?array
    {
        $schema = $build($event);

        return $schema ? EventWords::form($schema) : null;
    }

    public static function details(): array
    {
        // The paid fields show only when "People pay to register" is ticked.
        $paid = ['field' => 'is_paid', 'equals' => true];
        $statuses = [['value' => 'draft', 'label' => 'Draft (only admins see it)'], ['value' => 'published', 'label' => 'Published'], ['value' => 'cancelled', 'label' => 'Cancelled']];
        // What the app asks for: an end time, a Maps link for an event in person (settings).
        $conf = ConfProvider::from(Module::EVENT);

        // Event setup in steps, one node each down the left (create and edit; a record in
        // view mode reads as one page): Basics · When and where · Page look · Features (only
        // once a pack is built, EventFeatures) · Agenda (with Agenda ticked) · Seating (with Venue and seating ticked) ·
        // Registration · Tickets · Feedback · Review and publish. The optional ones say so,
        // and editing, any node opens its part (Save is on every step).
        return [
            'defaultFieldSize' => 'auto',
            'submitButtonLabel' => 'Save',
            'layout' => 'steps',
            'stepsNav' => 'side',
            'modes' => [
                'create' => ['endpoint' => '/events/manage', 'method' => 'POST'],
                'edit' => ['endpoint' => '/events/manage/{uid}', 'method' => 'PUT', 'allowDelete' => false],
                // Events are cancelled (status), not deleted: registrations point at them.
                // Opened, it shows as the component; Edit shows these fields.
                'view' => ['component' => EventTables::EVENT_DETAILS, 'allowDelete' => false],
            ],
            'fields' => [
                ['id' => 'basics', 'type' => 'section', 'label' => 'Event', 'description' => 'The basics people see first.', 'step' => 'basics', 'stepLabel' => 'Basics'],
                ['id' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                ['id' => 'organisation_id', 'label' => 'Organisation', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/events/manage/options/organisations', 'pickOnly' => true]],
                ['id' => 'type', 'label' => 'Type', 'type' => 'select', 'optionsFrom' => ['url' => '/events/manage/options/types']],
                ['id' => 'description', 'label' => 'Description', 'type' => 'textarea', 'rows' => 5, 'maxLength' => 10000],
                // On another website (super admins): its link; the features, places, food, tickets and feedback below are hidden then.
                ...BookingLink::fields(),
                ['id' => 'when', 'type' => 'section', 'label' => 'When and where', 'description' => 'Date and time, and where: in person or online.', 'step' => 'when'],
                ['id' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime-local', 'required' => true],
                ['id' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime-local', 'required' => (bool) ($conf->require_end_time ?? false)],
                ['id' => 'location_type', 'label' => 'Where', 'type' => 'radio', 'required' => true, 'default' => 'in_person', 'options' => [
                    ['value' => 'in_person', 'label' => 'In person'],
                    ['value' => 'online', 'label' => 'Online'],
                    ['value' => 'hybrid', 'label' => 'In person and online (each person chooses)'],
                ]],
                // In person: a saved venue (fills the place in and gives its seats), the place and address; online: the link; both: all of them.
                ...(in_array(EventFeatures::VENUE, EventFeatures::available(), true) ? [
                    ['id' => 'venue_id', 'showWhen' => ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], 'label' => 'Saved venue', 'type' => 'select', 'size' => 12, 'optionsFrom' => ['url' => '/events/manage/options/venues'],
                        'helperText' => 'One of your venues (Event → Venues): it fills the place in below, and people choose their seats on its seat map. Or leave it and type the place.'],
                    ['id' => 'venue_arrangement', 'showWhen' => [['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], BookingLink::HERE], 'label' => 'How it is set up', 'type' => 'select', 'size' => 12, 'optionsFrom' => ['url' => '/events/manage/options/arrangements'], 'placeholder' => 'Its first (or only) set-up',
                        'helperText' => 'Only for a venue set up in more than one way (e.g. Theatre or Round tables).'],
                ] : []),
                ['id' => 'venue', 'showWhen' => ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], 'label' => 'Place', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. School auditorium'],
                ['id' => 'address', 'showWhen' => ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], 'label' => 'Address', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 1000],
                ['id' => 'city', 'showWhen' => ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], 'label' => 'City', 'type' => 'text', 'maxLength' => 100, 'placeholder' => 'e.g. Kolkata', 'helperText' => 'People can find the event by its city.'],
                ['id' => 'maps_url', 'showWhen' => ['field' => 'location_type', 'equals' => ['in_person', 'hybrid']], 'label' => 'Google Maps link', 'type' => 'url', 'maxLength' => 500, 'placeholder' => 'https://maps.app.goo.gl/…', 'required' => (bool) ($conf->require_maps_link ?? false),
                    'helperText' => 'In Google Maps: Share → Copy link. The event page shows the map and "Open in Maps".'],
                ['id' => 'online_url', 'showWhen' => [['field' => 'location_type', 'equals' => ['online', 'hybrid']], BookingLink::HERE], 'label' => 'Online link', 'type' => 'url', 'maxLength' => 255, 'placeholder' => 'https://', 'helperText' => 'Sent only to people joining online once they are registered (and shown to them on the event page); never on the public page.'],
                ['id' => 'look', 'type' => 'section', 'label' => 'Page look', 'description' => 'How the event page looks to people. Leave it: a cover is made from the title.', 'step' => 'look', 'optional' => true],
                ['id' => 'cover_image', 'label' => 'Cover image', 'type' => 'file', 'accept' => 'image/jpeg,image/png,image/webp', 'helperText' => 'Suggested size: 1920 × 1080 px, with the words in its middle part (1440 × 1080). JPG, PNG or WEBP, up to 5 MB. Without one, a cover is made from the title in the colour below.',
                    'crop' => ['frame' => true, 'aspectRatio' => 16 / 9, 'maxSize' => 1920, 'safe' => 4 / 3, 'previews' => [
                        ['label' => 'Event page', 'ratio' => 16 / 9, 'width' => 240],
                        ['label' => 'Cards', 'ratio' => 4 / 3, 'width' => 140],
                        ['label' => 'Phone and app', 'ratio' => 4 / 3, 'width' => 100],
                        ['label' => 'Your lists', 'ratio' => 1, 'width' => 44, 'round' => true],
                    ]]],
                ['id' => 'remove_cover', 'showWhen' => ['field' => 'has_cover', 'equals' => true], 'label' => 'Remove the current cover image', 'type' => 'checkbox'],
                ['id' => 'theme', 'label' => 'Colour', 'type' => 'color', 'default' => Event::DEFAULT_COLOR, 'swatches' => self::THEME_SWATCHES, 'helperText' => 'Pick one, or any colour with the picker: the page, its cover and buttons use it.'],
                ...self::featuresStep(),
                ...self::agendaStep(),
                ['id' => 'registration', 'type' => 'section', 'label' => 'Registration', 'description' => 'Who can come, and from when until when.', 'step' => 'registration'],
                ['id' => 'registration_open', 'label' => 'Registration open', 'type' => 'checkbox', 'default' => true, 'helperText' => 'Untick to stop new registrations.'],
                ['id' => 'limit_places', 'showWhen' => BookingLink::HERE, 'label' => 'Limit the number of places', 'type' => 'checkbox'],
                ['id' => 'capacity', 'showWhen' => ['field' => 'limit_places', 'equals' => true], 'label' => 'How many places', 'type' => 'number', 'min' => 1, 'helperText' => 'Everyone counts: the person registering and each guest. In person and online: only those coming in person.'],
                ['id' => 'registration_opens_at', 'label' => 'First day and time to register', 'type' => 'datetime-local', 'helperText' => 'Before this, people see the event and when registration opens. Leave it empty to open registration straight away.'],
                ['id' => 'registration_closes_at', 'label' => 'Last day and time to register', 'type' => 'datetime-local', 'helperText' => 'After this, nobody can register. Leave it empty to keep registration open until the event starts.'],
                // Food: none, included, or paid (EventMeals).
                ...EventMeals::settingsFields(),
                ['id' => 'paid', 'showWhen' => BookingLink::HERE, 'type' => 'section', 'label' => 'Tickets', 'description' => 'A free event needs nothing here. For a paid one, tick the box and add each ticket with its price.', 'step' => 'tickets'],
                ['id' => 'is_paid', 'showWhen' => BookingLink::HERE, 'label' => 'People pay to register', 'type' => 'checkbox', 'helperText' => 'Tick it to add tickets with their prices. Leave it for a free event.'],
                [
                    'id' => 'tickets',
                    'showWhen' => $paid,
                    'label' => 'Tickets',
                    'type' => 'repeater',
                    'addLabel' => 'Add ticket',
                    'rowLabel' => 'Ticket',
                    'helperText' => 'Each person registering picks one, e.g. Pass ₹600, Child ₹0, Crew ₹0 (admins only). Combinations (e.g. the pass with a membership) are bundles made in Commerce → Products: they are offered here automatically.',
                    'fields' => [
                        ['id' => 'product_id', 'type' => 'hidden'],
                        ['id' => 'name', 'label' => 'Ticket name', 'type' => 'text', 'required' => true, 'maxLength' => 120, 'placeholder' => 'e.g. Standard'],
                        ['id' => 'price', 'label' => 'Price, ₹', 'type' => 'number', 'required' => true, 'min' => 0, 'step' => '0.01', 'placeholder' => '0 for free'],
                        ['id' => 'limit', 'label' => 'How many can be sold', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit'],
                        ['id' => 'includes', 'label' => "What's included", 'type' => 'text', 'maxLength' => 255, 'placeholder' => 'e.g. Lunch, T-shirt'],
                        ['id' => 'for', 'label' => "Who it's for", 'type' => 'select', 'required' => true, 'options' => [
                            ['value' => 'adults', 'label' => 'Adults'],
                            ['value' => 'children', 'label' => 'Children (up to the age below)'],
                            ['value' => 'everyone', 'label' => 'Everyone'],
                        ]],
                        // Only for "In person and online" events: tickets for one way of attending (e.g. a cheaper online pass).
                        ['id' => 'attend', 'label' => 'For (in person and online events)', 'type' => 'select', 'default' => 'both', 'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventProducts::ATTEND_LABELS), EventProducts::ATTEND_LABELS)],
                        ...EarlyBird::fields(),
                        ...self::zoneField(),
                        ['id' => 'admin_only', 'label' => 'Only admins can give it (crew, invited guests)', 'type' => 'checkbox'],
                    ],
                ],
                ['id' => 'with_membership', 'showWhen' => $paid, 'label' => 'Registration includes membership of the organisation', 'type' => 'checkbox', 'helperText' => "People registering join: their ticket includes the membership (a bundle in Commerce with a ticket and a membership), and they're asked the membership details (e.g. what they completed at the school and when). Guests may join too."],
                ['id' => 'ask_donation', 'showWhen' => $paid, 'label' => 'Ask for a donation', 'type' => 'checkbox', 'helperText' => "An optional amount, paid together with the tickets. It uses the organisation's donation product in Commerce; saving makes one if there is none."],
                ['id' => 'child_age', 'showWhen' => $paid, 'label' => 'Children are up to age (included)', 'type' => 'number', 'min' => 0, 'max' => 17, 'default' => 5, 'helperText' => 'Someone registering a child picks "Child": they get the ticket for children (e.g. free).'],
                ['id' => 'feedback', 'showWhen' => BookingLink::HERE, 'type' => 'section', 'label' => 'Feedback and ratings', 'description' => 'Ask attendees how it went, once the event starts.', 'step' => 'feedback', 'stepLabel' => 'Feedback', 'optional' => true],
                ['id' => 'feedback_enabled', 'showWhen' => BookingLink::HERE, 'label' => 'Ask attendees for feedback', 'type' => 'checkbox', 'helperText' => 'Opens when the event starts; questions start from the event type\'s set.'],
                // Review and publish: a summary of the steps above (each with Edit), then who sees it and its status.
                ['id' => 'publish', 'type' => 'section', 'label' => 'Review and publish', 'description' => 'Check what you entered (Edit goes back to that step), then choose who sees it and save it as a draft or publish it.', 'step' => 'publish', 'stepLabel' => 'Review', 'review' => true],
                BookingLink::previewField(),
                ['id' => 'visibility', 'label' => 'Who can see it', 'type' => 'select', 'required' => true, 'default' => 'members', 'options' => [
                    ['value' => 'members', 'label' => 'Members'],
                    ['value' => 'public', 'label' => 'Everyone (public page)'],
                ]],
                ['id' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'default' => 'draft', 'options' => $statuses],
            ],
        ];
    }

    /**
     * Choose features: the packs this event uses (Core is always on). No step at all while
     * no pack is built, so organisers don't walk through a list they can't choose from.
     */
    private static function featuresStep(): array
    {
        if (EventFeatures::available() === []) {
            return [];
        }

        return [
            ['id' => 'features_section', 'showWhen' => BookingLink::HERE, 'type' => 'section', 'label' => 'Choose features', 'description' => 'Switch on what this event needs. Always included: tickets and early bird, registration, the pay page, passes with QR, check-in, emails, feedback and the event page.', 'step' => 'features', 'stepLabel' => 'Features', 'optional' => true],
            ['id' => 'features', 'showWhen' => BookingLink::HERE, 'label' => 'Feature packs', 'type' => 'checkbox', 'options' => EventFeatures::options(), 'helperText' => 'Packs marked "coming soon" are on their way. A saved venue chosen in When and where turns on Venue and seating.'],
        ];
    }

    /**
     * Agenda (with Agenda ticked): its items, saved as the event's sessions (EventSchedule::saveAgenda).
     * What else a session has (description, seats, online link) is on its own form in Days and sessions.
     */
    private static function agendaStep(): array
    {
        if (! in_array(EventFeatures::SCHEDULE, EventFeatures::available(), true)) {
            return [];
        }
        $on = [['field' => 'features', 'equals' => EventFeatures::SCHEDULE], BookingLink::HERE];
        $items = [
            'id' => 'agenda',
            'showWhen' => $on,
            'type' => 'repeater',
            'rowLabel' => 'Item',
            'addLabel' => 'Add agenda item',
            'fields' => [
                ['id' => 'uid', 'type' => 'hidden'],
                ['id' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                ['id' => 'starts_at', 'label' => 'Starts', 'type' => 'datetime-local', 'required' => true],
                // A saved item that never had an end may stay without (EventSchedule::agendaProblems()).
                ['id' => 'ends_at', 'label' => 'Ends', 'type' => 'datetime-local', 'requiredWhen' => ['field' => 'uid', 'equals' => '']],
                ['id' => 'room', 'label' => 'Room', 'type' => 'text', 'maxLength' => 80, 'placeholder' => 'e.g. Main hall'],
                ['id' => 'speakers', 'label' => 'Speakers', 'type' => 'text', 'maxLength' => 2000, 'placeholder' => 'Names, with a comma between them'],
                ['id' => 'is_fixed', 'label' => 'Fixed time', 'type' => 'checkbox', 'helperText' => ScheduleForms::FIXED_HELP],
            ],
        ];
        // The edit panel is half the window: two in a row there, so that the times can be read.
        $sizes = ['title' => 12, 'starts_at' => 6, 'ends_at' => 6, 'room' => 6, 'speakers' => 6];
        $inPanel = array_map(fn (array $field) => $field + (isset($sizes[$field['id']]) ? ['size' => $sizes[$field['id']]] : []), $items['fields']);

        return [
            ['id' => 'agenda_section', 'type' => 'section', 'label' => 'Agenda', 'step' => 'agenda', 'optional' => true, 'showWhen' => $on],
            // The agenda as it was when the form was opened: changed meanwhile, the save is refused.
            ['id' => 'agenda_token', 'type' => 'hidden'],
            ['showIn' => ['create', 'view']] + $items,
            ['showIn' => ['edit'], 'fields' => $inPanel] + $items,
        ];
    }

    /** What seats a ticket is for (Venue and seating): a price category or a zone; a seat there is this ticket. */
    private static function zoneField(): array
    {
        return in_array(EventFeatures::VENUE, EventFeatures::available(), true)
            // Full width: its choices say the venue too ("Lakeside Town Hall: Gold seats", "… : Balcony").
            // Only the event's venue (as set up for it): the list follows the venue chosen in When and where.
            ? [['id' => 'zone', 'label' => 'Seats it is for', 'type' => 'select', 'size' => 12, 'optionsFrom' => ['url' => '/events/manage/options/zones', 'with' => ['venue' => 'venue_id', 'arrangement' => 'venue_arrangement']], 'placeholder' => 'Any seat',
                'helperText' => 'A price category (VIP, Gold…) or a block of the venue chosen in When and where: a seat there is this pass. Any seat: for seats with no pass of their own.']]
            : [];
    }

    /** A saved venue: where it is, and its zones (blocks): seats in rows, round tables, or open. */
    public static function venue(): array
    {
        $numbered = ['field' => 'kind', 'equals' => EventVenueZone::KIND_NUMBERED];
        $places = ['field' => 'kind', 'equals' => [EventVenueZone::KIND_NUMBERED, EventVenueZone::KIND_TABLES]];

        return [
            'submitButtonLabel' => 'Save',
            'modes' => [
                'create' => ['endpoint' => '/events/manage/venues', 'method' => 'POST'],
                'edit' => ['endpoint' => '/events/manage/venues/{uid}', 'method' => 'PUT', 'allowDelete' => false],
                // Edit: the venue's own page (its address), the live seat plan beside its zones.
                'view' => ['component' => EventTables::VENUE_DETAILS, 'allowDelete' => false, 'editUrl' => '/events/manage/venues/{uid}/edit'],
            ],
            'fields' => [
                ['id' => 'place', 'type' => 'section', 'label' => 'Venue', 'description' => 'A place you hold events at. Draw its zones and seats once; each event then chooses it, and people choose their seats.'],
                ['id' => 'organisation_id', 'label' => 'Organisation', 'type' => 'select', 'required' => true, 'optionsFrom' => ['url' => '/events/manage/options/organisations', 'pickOnly' => true]],
                ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. Rabindra Sadan'],
                ['id' => 'address', 'label' => 'Address', 'type' => 'textarea', 'rows' => 2, 'maxLength' => 1000],
                ['id' => 'city', 'label' => 'City', 'type' => 'text', 'maxLength' => 100],
                ['id' => 'maps_url', 'label' => 'Google Maps link', 'type' => 'url', 'maxLength' => 500, 'placeholder' => 'https://maps.app.goo.gl/…'],
                ['id' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true, 'default' => EventVenue::STATUS_ACTIVE, 'options' => [
                    ['value' => EventVenue::STATUS_ACTIVE, 'label' => 'In use: events can choose it'],
                    ['value' => EventVenue::STATUS_INACTIVE, 'label' => 'Not in use'],
                ]],
                ['id' => 'zones_section', 'type' => 'section', 'label' => 'Seats', 'description' => 'Draw the venue as zones (parts of it), front first. Start from a ready-made layout and change it: the seat plan below shows it as people will see it, as you type.'],
                // A ready-made layout to start from (a new venue): picking one fills the zones in.
                ['id' => 'start', 'label' => 'Start from', 'type' => 'select', 'showIn' => ['create'], 'size' => 12, 'options' => self::venueStarts(), 'helperText' => 'Fills the zones in for you to change: names, rows, prices.'],
                [
                    'id' => 'zones',
                    'label' => 'Zones',
                    'type' => 'repeater',
                    // Beside the live seat plan on a wide screen (full width in view mode's narrow panel).
                    'size' => ['xs' => 12, 'xl' => 7],
                    'rowLabel' => 'Zone',
                    'addLabel' => 'Add zone',
                    // Card rows: the rarer settings under "More" (open when one is filled in).
                    'moreLabel' => 'More: aisles, floor and side, entrance, set-up, shape',
                    'fields' => [
                        // A line each: what it is; its rows; its seats; its price and place; where people go in.
                        // The zone it is (saving keeps the zone and people's seats in it; without it the zone is made again).
                        ['id' => 'uid', 'type' => 'hidden'],
                        ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 80, 'placeholder' => 'e.g. Stalls, Left block'],
                        ['id' => 'kind', 'label' => 'Seats', 'type' => 'select', 'required' => true, 'default' => EventVenueZone::KIND_NUMBERED, 'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventVenueZone::KINDS), EventVenueZone::KINDS)],
                        ['id' => 'capacity', 'showWhen' => ['field' => 'kind', 'equals' => EventVenueZone::KIND_OPEN], 'label' => 'How many people', 'type' => 'number', 'required' => true, 'min' => 1],
                        ['id' => 'rows', 'showWhen' => $places, 'size' => 12, 'label' => 'Rows (or tables) and seats', 'type' => 'textarea', 'required' => true, 'maxLength' => 2000, 'placeholder' => "A-C: 10\nD-J: 20", 'helperText' => 'One line per group. Rows: A-C: 10 = rows A, B and C with 10 seats each. Tables: 1-10: 8 = tables 1 to 10 with 8 chairs each.'],
                        ['id' => 'aisles', 'more' => true, 'showWhen' => $numbered, 'label' => 'Aisle after seat', 'type' => 'text', 'maxLength' => 100, 'placeholder' => 'e.g. 5, 15', 'helperText' => 'A gap in each row after these seats.'],
                        ['id' => 'blocked', 'more' => true, 'showWhen' => $places, 'label' => 'Seats nobody can choose', 'type' => 'text', 'maxLength' => 1000, 'placeholder' => 'e.g. A1, B3-B5', 'helperText' => 'Or click them on the seat plan once saved.'],
                        ['id' => 'row_categories', 'more' => true, 'showWhen' => $places, 'label' => 'Rows with another category', 'type' => 'text', 'maxLength' => 500, 'placeholder' => 'e.g. A-C: VIP; J-K: Silver', 'helperText' => 'Those rows\' price category instead.'],
                        ['id' => 'category', 'label' => 'Price category', 'type' => 'text', 'maxLength' => 60, 'placeholder' => 'e.g. Gold', 'helperText' => 'Passes are for a category or a zone.'],
                        ['id' => 'floor', 'more' => true, 'label' => 'Floor', 'type' => 'text', 'maxLength' => 60, 'placeholder' => 'e.g. Ground, Balcony', 'helperText' => 'Leave empty with one floor.'],
                        ['id' => 'side', 'more' => true, 'label' => 'Side', 'type' => 'select', 'options' => [['value' => '', 'label' => 'The whole width'], ...array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventVenueZone::SIDES), EventVenueZone::SIDES)], 'helperText' => 'Blocks side by side: Left, Centre, Right.'],
                        ['id' => 'gate', 'more' => true, 'label' => 'Entrance', 'type' => 'text', 'maxLength' => 80, 'placeholder' => 'e.g. Gate 2', 'helperText' => 'Shown on the pass of people seated here.'],
                        ['id' => 'arrangement', 'more' => true, 'label' => 'Arrangement', 'type' => 'text', 'maxLength' => 60, 'placeholder' => 'e.g. Theatre, Round tables', 'helperText' => 'Leave empty if the venue is set up one way.'],
                        // Its shape (the layout editor places and turns it on the plan too).
                        ['id' => 'row_offsets', 'more' => true, 'showWhen' => $numbered, 'label' => 'Rows that start further in', 'type' => 'text', 'maxLength' => 500, 'placeholder' => 'e.g. A-B: 2; C: 1', 'helperText' => 'By so many seats, e.g. a block narrowing at the front.'],
                        ['id' => 'curve', 'more' => true, 'showWhen' => $numbered, 'label' => 'Rows', 'type' => 'select', 'options' => [['value' => '', 'label' => 'As the map draws them'], ...array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventVenueZone::CURVES), EventVenueZone::CURVES)]],
                        ['id' => 'angle', 'more' => true, 'label' => 'Turned by (degrees)', 'type' => 'number', 'min' => -180, 'max' => 180, 'placeholder' => 'e.g. 20', 'helperText' => 'A block at an angle to the stage (or drag it on the layout).'],
                    ],
                ],
                // The seats as people will see them, drawn again as the zones are typed (nothing saved).
                ['id' => 'seat_preview', 'type' => 'preview', 'label' => 'Seat plan', 'url' => '/events/manage/venues/preview', 'size' => ['xs' => 12, 'xl' => 5], 'showIn' => ['create', 'edit']],
            ],
        ];
    }

    /**
     * Ready-made layouts a new venue starts from ("Start from"): each fills the
     * zones in, to change. Generic shapes of halls, no particular venue.
     */
    private static function venueStarts(): array
    {
        $numbered = EventVenueZone::KIND_NUMBERED;
        // Every field of a zone, blank: the layout's own values go over it.
        $blank = fn (string $name) => ['name' => $name, 'kind' => $numbered, 'rows' => '', 'aisles' => '', 'blocked' => '', 'row_categories' => '', 'category' => '', 'floor' => '', 'side' => '', 'gate' => '', 'arrangement' => '', 'capacity' => ''];
        $zone = fn (string $name, array $more) => array_merge($blank($name), $more);

        return [
            ['value' => '', 'label' => 'Nothing: I will add the zones myself'],
            ['value' => 'hall', 'label' => 'A hall: rows with an aisle in the middle', 'fill' => ['zones' => [
                $zone('Hall', ['rows' => 'A-L: 16', 'aisles' => '8']),
            ]]],
            ['value' => 'theatre', 'label' => 'A theatre: three blocks and a balcony, with prices', 'fill' => ['zones' => [
                $zone('Left block', ['rows' => 'A-H: 6', 'side' => 'left', 'floor' => 'Ground', 'category' => 'Silver']),
                $zone('Centre block', ['rows' => 'A-H: 10', 'side' => 'centre', 'floor' => 'Ground', 'category' => 'Gold', 'row_categories' => 'A-B: VIP']),
                $zone('Right block', ['rows' => 'A-H: 6', 'side' => 'right', 'floor' => 'Ground', 'category' => 'Silver']),
                $zone('Balcony', ['rows' => 'AA-DD: 16', 'aisles' => '8', 'floor' => 'Balcony', 'category' => 'Regular']),
            ]]],
            ['value' => 'tables', 'label' => 'Round tables (a dinner or a gala)', 'fill' => ['zones' => [
                $zone('Tables', ['kind' => EventVenueZone::KIND_TABLES, 'rows' => '1-12: 8']),
            ]]],
            ['value' => 'open', 'label' => 'Open: a lawn or standing, no seat numbers', 'fill' => ['zones' => [
                $zone('Lawn', ['kind' => EventVenueZone::KIND_OPEN, 'capacity' => 200, 'rows' => '']),
            ]]],
            ['value' => 'two', 'label' => 'One hall set up two ways: rows, or round tables', 'fill' => ['zones' => [
                $zone('Hall', ['rows' => 'A-J: 14', 'aisles' => '7', 'arrangement' => 'Theatre']),
                $zone('Tables', ['kind' => EventVenueZone::KIND_TABLES, 'rows' => '1-10: 8', 'arrangement' => 'Round tables']),
            ]]],
        ];
    }

    /**
     * The free registration form; with an event that asks "Which days will you
     * come?" (Schedule), that question too.
     */
    public static function registration(?Event $event = null): array
    {
        $days = $event ? app(EventSchedule::class)->daysField($event) : null;

        return [
            'endpoint' => '/events/{uid}/register',
            'method' => 'POST',
            'submitButtonLabel' => 'Register',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'disableSnackbar' => true,
            'fields' => [
                ['id' => 'guests', 'label' => 'Guests coming with you', 'type' => 'number', 'min' => 0, 'max' => 10],
                ...($event ? EventMeals::countFields($event) : []),
                ...($days ? [$days] : []),
                ['id' => 'note', 'label' => 'Note', 'type' => 'text', 'maxLength' => 500, 'placeholder' => 'e.g. dietary needs'],
            ],
        ];
    }

    /**
     * The free registration form of an event (its slug): the shared one, or the
     * event's own (event-registration-{uid}) when it asks which days people come, or their meals.
     */
    public static function registrationFormFor(Event $event): string
    {
        return self::hasOwnRegistration($event) ? self::REGISTRATION.'-'.strtolower($event->uid) : self::REGISTRATION;
    }

    private static function hasOwnRegistration(Event $event): bool
    {
        return ! $event->is_paid && (app(EventSchedule::class)->asksDays($event) || EventMeals::asked($event));
    }

    /** Schedule: the registrant's "Change days" form of an event (its slug), or null when it doesn't ask. */
    public static function myDaysFormFor(Event $event): ?string
    {
        return app(EventSchedule::class)->asksDays($event) ? ScheduleForms::myDaysSlug($event->uid) : null;
    }

    /**
     * The paid registration form filled in from their account (the website's form and the
     * apps): their name only when it's really theirs (not guessed from their email at
     * sign-up), their mobile only when it's theirs (verified, or saved by them) as code +
     * number, their email, the gender they saved in their profile, and their membership details when the membership module knows them.
     *
     * @return array<string, mixed>
     */
    public static function paidPrefill(Event $event, $user): array
    {
        return array_filter(['name' => PersonName::real($user)])
            + array_combine(['phone_code', 'phone'], PersonPhone::real($user) ?? [Phone::defaultCode(), ''])
            + ['email' => $user->email ?? '', 'guests' => []]
            + PersonGender::values($user, array_keys(EventRegistration::genders()))
            + ($event->is_paid && app()->bound(MembershipDetails::class)
                ? app(MembershipDetails::class)->prefill($event, $user)
                : []);
    }

    /**
     * A form as the apps get it (the event API): in the app's word for a ticket, with the options
     * of master data lists filled in (the website's forms get them from user-interface's form API).
     */
    public static function served(array $schema): array
    {
        return FormSchemaOptions::expand(EventWords::form($schema));
    }

    public static function paidRegistration(Event $event, bool $admin): array
    {
        $organisation = $event->organisation?->name ?? 'the organisation';
        $pairs = fn (array $map) => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys($map), $map);
        // Master data (filled in when the form is served): an admin's change shows at once.
        $genders = EventRegistration::genderOptions();
        // Every country's code (foundation's list, the usual ones first).
        $codes = Phone::options();
        $age = (int) $event->paid('child_age');
        $ages = [['value' => 'adult', 'label' => 'Adult (over '.$age.')'], ['value' => 'child', 'label' => 'Child ('.$age.' or under)']];

        // Membership details (e.g. community's alumni: what they completed at the school).
        $details = app()->bound(MembershipDetails::class) ? app(MembershipDetails::class) : null;
        $memberLabel = $details ? $details->memberLabel($event) : 'Member';
        // Only an event that sells a membership asks about it: the person registering joins
        // (their details asked directly); a guest may be one too (asked per guest).
        $sellsMembership = EventProducts::sellsMembership($event);
        $memberFields = $details && $sellsMembership ? $details->fields($event) : [];
        $member = ['field' => 'member', 'equals' => true];
        $withMember = fn (array $fields) => array_map(fn ($f) => $f + ['showWhen' => $member], $fields);

        // A ticket to choose only when there is a choice (else it's picked from age and membership).
        $hybrid = $event->isHybrid();
        $label = fn ($t) => $t['name'].' · '.($t['product']->priceNow() > 0 ? '₹'.rtrim(rtrim(number_format($t['product']->priceNow(), 2), '0'), '.') : 'Free')
            // At a price for now (e.g. early bird): says so.
            .(($phase = $t['product']->phaseNow()) ? ' ('.lcfirst($phase->label).')' : '')
            // In person and online: a ticket for one way only says so.
            .($hybrid && ($t['attend'] ?? 'both') !== 'both' ? ' · '.strtolower(EventProducts::ATTEND_LABELS[$t['attend']]) : '')
            .(! empty($t['admin_only']) ? ' · admins only' : '');
        // A Ticket list only when a person really has a choice (e.g. Early bird or Standard); admins always.
        // In person and online: a choice within the tickets for one way of attending.
        $choice = $admin;
        foreach ($hybrid ? array_keys(EventRegistration::ATTEND_MODES) : [null] as $mode) {
            $choice = $choice || count(EventProducts::ticketsFor($event, 'adult', $admin, $mode)) > 1 || count(EventProducts::ticketsFor($event, 'child', $admin, $mode)) > 1;
        }
        // Meals are for those coming in person, where the event has food (EventMeals); "In person and online": only after In person.
        $inPerson = ['field' => 'attend_mode', 'equals' => EventRegistration::ATTEND_IN_PERSON];
        $meal = EventMeals::field($event, $admin);
        $meals = $meal ? [$hybrid ? $meal + ['showWhen' => $inPerson] : $meal] : [];
        $mine = $admin ? null : EventProducts::registrantTicket($event);
        // Three lines, e.g.:
        //   Selected Pass: Alumnus Pass with Annual Membership — ₹600
        //   This pass includes your membership, valid from 1 January 2027 to 31 December 2027.
        //   Already paid for your 2027 membership? You will be issued the event pass at no additional membership charge.
        $period = $mine && $mine['bundle'] ? EventProducts::membershipPeriod($mine) : null;
        $mineText = $mine
            ? implode("\n", array_filter([
                EventWords::t('Selected Ticket').': '.str_replace(' · ', ' — ', $label($mine)),
                $mine['bundle'] && $sellsMembership
                    ? EventWords::t('This ticket includes your membership').($period['text'] ?? null ? ', '.$period['text'] : '').'.'
                    : null,
                $mine['bundle'] && $sellsMembership
                    ? 'Already paid for your '.($period['year'] ?? null ? $period['year'].' ' : '').'membership? '.EventWords::t('You will be issued the event ticket at no additional membership charge.')
                    : null,
            ]))
            : null;
        $ticketOptions = array_map(fn ($t) => ['value' => (string) $t['product']->id, 'label' => $label($t)], EventProducts::tickets($event, $admin));
        $ticket = ['id' => 'ticket', 'label' => 'Ticket', 'type' => 'select'];
        $picked = $ticket + ['options' => [['value' => '', 'label' => 'Chosen for me'], ...$ticketOptions], 'helperText' => 'Leave "Chosen for me": by age, and with membership for a '.strtolower($memberLabel).'.'];
        // Where nothing decides it (EventProducts::mustChoose), they choose: no "Chosen for me" to leave.
        $asked = $ticket + ['required' => true, 'options' => $ticketOptions];
        $ticket = EventProducts::mustChoose($event, ['adult'], $admin) ? $asked : $picked;
        $guestTicket = EventProducts::mustChoose($event, ['adult', 'child'], $admin) ? $asked : array_diff_key($picked, ['helperText' => 1]);

        $fields = [
            // In person and online: how they attend, first (it decides the meals and the tickets).
            ...($hybrid ? [
                ['id' => 'attending', 'type' => 'section', 'label' => 'How '.($admin ? 'they' : 'you').' will attend', 'description' => 'Each guest chooses their own way below. Online: the link comes by email once registered.'],
                ['id' => 'attend_mode', 'label' => 'Attending', 'type' => 'radio', 'required' => true, 'options' => $pairs(EventRegistration::ATTEND_MODES)],
            ] : []),
            ['id' => 'you', 'type' => 'section', 'label' => $admin ? 'Attendee' : 'You', 'description' => $admin ? 'The person registering (an account with this email is linked).' : trim("Your details for the organisers.\n".($mineText ?? ''))],
            ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255],
            // Their own email and mobile: Verify, then a tick (user-interface "verify": "self"); the
            // organiser's Add attendee is someone else's: the country code in the box only.
            ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => ! $admin, 'maxLength' => 255] + ($admin ? [] : ['verify' => 'self']),
            ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'required' => true, 'default' => Phone::defaultCode(), 'options' => $codes],
            ['id' => 'phone', 'label' => EventWords::mobile(), 'type' => 'tel', 'required' => true, 'maxLength' => 20, 'placeholder' => 'e.g. 98000 00000', 'codeField' => 'phone_code'] + ($admin ? [] : ['verify' => 'self']),
            ['id' => 'gender', 'label' => 'Gender', 'type' => 'select', 'required' => true] + $genders,
            // "Save my gender to my profile": their own only, while none is saved.
            ...($admin ? [] : PersonGender::fields()),
            ...$meals,
            ...($admin && $sellsMembership
                // Admins add anyone (crew, guests): they say whether the person is a member.
                ? [['id' => 'member', 'label' => 'Joining as a member', 'type' => 'checkbox'], ...$withMember($memberFields)]
                // The person registering joins: their details directly.
                : $memberFields),
            ...($choice ? [$ticket] : []),
            ['id' => 'people', 'type' => 'section', 'label' => 'Guests', 'description' => 'Anyone coming with you.'],
            [
                'id' => 'guests',
                'type' => 'repeater',
                // Each guest as a card: "Guest 1", "Guest 2"…
                'rowLabel' => 'Guest',
                'addLabel' => 'Add guest',
                'fields' => [
                    ...($sellsMembership ? [['id' => 'member', 'label' => 'Joining as a member?', 'type' => 'checkbox', 'showWhen' => ['field' => 'age_group', 'equals' => 'adult'], 'helperText' => self::guestMemberHelp($memberLabel, $organisation)]] : []),
                    ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                    ['id' => 'relation', 'label' => $admin ? 'Relation to the attendee' : 'Relation to you', 'type' => 'select', 'required' => true] + EventRegistration::relationOptions(),
                    // In person and online: each guest chooses; their meal shows after "In person" (this card's own field).
                    ...($hybrid ? [['id' => 'attend_mode', 'label' => 'Attending', 'type' => 'radio', 'required' => true, 'default' => EventRegistration::ATTEND_IN_PERSON, 'options' => $pairs(EventRegistration::ATTEND_MODES)]] : []),
                    // A member is an adult: "Child" only while "Joining as a member?" is No.
                    ['id' => 'age_group', 'label' => 'Adult or child', 'type' => 'select', 'required' => true, 'default' => 'adult', 'options' => $sellsMembership
                        ? [$ages[0], $ages[1] + ['showWhen' => ['field' => 'member', 'equals' => false]]]
                        : $ages],
                    ['id' => 'gender', 'label' => 'Gender', 'type' => 'select', 'required' => true] + $genders,
                    // In person and online: shown after "In person" (the form's field, outside the card).
                    ...$meals,
                    ...$withMember($memberFields),
                    // Optional; needed for a guest joining as a member (the membership is theirs).
                    ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'maxLength' => 255] + ($sellsMembership ? ['requiredWhen' => $member] : []),
                    // An adult's mobile (a child's is yours): optional; needed for a member.
                    ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'default' => Phone::defaultCode(), 'options' => $codes, 'showWhen' => ['field' => 'age_group', 'equals' => 'adult']],
                    ['id' => 'phone', 'label' => EventWords::mobile(), 'type' => 'tel', 'maxLength' => 20, 'placeholder' => 'e.g. 98000 00000', 'showWhen' => ['field' => 'age_group', 'equals' => 'adult']]
                    + ($sellsMembership && ! $admin ? ['requiredWhen' => $member] : []),
                    ...($choice ? [$guestTicket] : []),
                ],
            ],
        ];
        // Schedule: "Which days will you come?" (the organisers' setting).
        if ($days = app(EventSchedule::class)->daysField($event, $admin)) {
            $fields[] = ['id' => 'days_section', 'type' => 'section', 'label' => 'Days', 'description' => 'The event runs over several days.'];
            $fields[] = $days;
        }
        // A donation: when the event asks for one (the organisation's donation product, in commerce).
        if ($donation = EventProducts::donationOffered($event)) {
            // The ask: the product's "Why give" message (set in commerce), else a plain line.
            // Stands out (a tinted panel), so people notice they can give.
            $fields[] = ['id' => 'giving', 'type' => 'section', 'label' => 'Support '.$organisation, 'highlight' => true,
                'description' => $donation->donationMessage() ?? 'Would you like to add a donation? Every gift helps '.$organisation.'. It is optional.'];
            // The donation product's limits (its minimum, else ₹1; its maximum if set).
            $limits = $donation->amountLimits();
            $amount = ['id' => 'donation', 'type' => 'number', 'min' => $limits['min'], 'step' => '1', 'helperText' => $donation->amountLimitsText().'.']
                + ($limits['max'] !== null ? ['max' => $limits['max']] : []);
            if ($suggested = $donation->suggestedAmounts()) {
                // Its suggested amounts as buttons (one marked "Suggested") and "Other amount"; none picked beforehand.
                $highlight = $donation->highlightedAmount();
                $options = array_map(fn (float $a) => ['value' => rtrim(rtrim(number_format($a, 2, '.', ''), '0'), '.'), 'label' => $donation->formatAmount($a)]
                    + ($a === $highlight ? ['highlight' => true, 'badge' => 'Suggested'] : []), $suggested);
                $options[] = ['value' => 'other', 'label' => 'Other amount'];
                // Not a choice: a plain "No thanks" that un-picks an amount, shown once one is picked (nothing picked = no donation).
                $options[] = ['value' => 'none', 'label' => 'No thanks', 'clear' => true];
                $fields[] = ['id' => 'donation_choice', 'label' => 'Choose an amount', 'type' => 'radio', 'display' => 'buttons', 'options' => $options];
                $fields[] = $amount + ['label' => 'Your amount', 'placeholder' => 'Enter the amount', 'showWhen' => ['field' => 'donation_choice', 'equals' => 'other']];
            } else {
                $fields[] = $amount + ['label' => 'Donation, ₹', 'placeholder' => 'No donation', 'helperText' => $donation->amountLimitsText().'; leave empty for none.'];
            }
        }
        // Free passes and money off: asked when the event has a code.
        $code = app(EventCodes::class)->askedFor($event, $admin)
            ? [['id' => 'code', 'label' => 'Discount or free pass code', 'type' => 'text', 'maxLength' => 40, 'placeholder' => 'If you have one']]
            : [];
        if ($admin) {
            array_push($fields, ...$code);
            $fields[] = ['id' => 'note', 'label' => 'Note', 'type' => 'text', 'maxLength' => 500];
        } else {
            $links = $event->organisation && class_exists(OrganisationPolicies::class) ? OrganisationPolicies::links($event->organisation) : [];
            // Seating: an app draws the seat map in this section (GET public/events/{uid}/seats); without one chosen, the best seats left are given.
            if (app(EventSeating::class)->isOn($event)) {
                $fields[] = ['id' => 'seats', 'type' => 'section', 'label' => 'Seats', 'description' => 'Everyone coming gets the best seats left, side by side where possible, in the part of the venue their ticket is for.'];
            }
            // The total, worked out as the form is filled in (events/show.blade.php fills it).
            $fields[] = ['id' => 'summary', 'type' => 'section', 'label' => 'Total', 'description' => 'What you pay for everyone above.'];
            array_push($fields, ...$code);
            $fields[] = ['id' => 'agree', 'type' => 'section', 'label' => 'Agreement'];
            $fields[] = ['id' => 'accept_terms', 'label' => 'I agree to the Terms and the Privacy policy', 'type' => 'checkbox', 'required' => true, 'links' => $links];
        }

        return [
            'endpoint' => $admin ? '/events/manage/{uid}/attendees' : '/events/{uid}/pay-register',
            'method' => 'POST',
            'submitButtonLabel' => $admin ? 'Add attendee' : 'Continue to payment',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'defaultFieldSize' => 'auto',
            // The pages show the message themselves (flash).
            'disableSnackbar' => true,
            'fields' => $fields,
        ];
    }

    /** The registration form again, filled in, to change who comes before paying (no terms: agreed already). */
    public static function paidChange(Event $event): array
    {
        $form = self::paidRegistration($event, false);
        $form['endpoint'] = '/events/{uid}/pay-register/change';
        $form['submitButtonLabel'] = 'Save changes';
        $form['fields'] = array_values(array_filter($form['fields'], fn ($f) => ! in_array($f['id'] ?? null, ['agree', 'accept_terms', PersonGender::ASK, PersonGender::SAVE], true)));

        return $form;
    }

    /** A code of a paid event: a new one, or changing one (the code itself and its ticket stay). */
    public static function code(bool $new): array
    {
        return [
            'defaultFieldSize' => 'auto',
            'submitButtonLabel' => $new ? 'Make the code' : 'Save',
            ...($new ? ['endpoint' => '/events/manage/{uid}/codes', 'method' => 'POST', 'allowCancel' => false, 'disableSnackbar' => true] : []),
            'modes' => $new
                ? ['edit' => ['allowCancel' => false, 'allowDelete' => false]]
                // Switched off, not deleted: the orders that used it point at it.
                : ['edit' => ['endpoint' => '/events/manage/codes/{uid}', 'method' => 'PUT', 'allowDelete' => false], 'view' => ['allowDelete' => false]],
            'fields' => [
                ['id' => 'name', 'label' => 'Who or what it is for', 'type' => 'text', 'required' => true, 'maxLength' => 120, 'placeholder' => 'e.g. Speakers'],
                ...($new ? [
                    ['id' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'maxLength' => 40, 'placeholder' => 'e.g. SPEAKER2027', 'helperText' => 'What people type. Letters, numbers, - and _; capitals don\'t matter.'],
                ] : []),
                ['id' => 'what', 'label' => 'It gives', 'type' => 'radio', 'required' => true, 'default' => EventCodes::FREE, 'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(EventCodes::WHAT), EventCodes::WHAT)],
                ['id' => 'percent', 'label' => 'Percent off', 'type' => 'number', 'required' => true, 'min' => 1, 'max' => 100, 'step' => '0.01', 'showWhen' => ['field' => 'what', 'equals' => EventCodes::PERCENT]],
                ['id' => 'amount', 'label' => 'Amount off each ticket, ₹', 'type' => 'number', 'required' => true, 'min' => 1, 'step' => '0.01', 'showWhen' => ['field' => 'what', 'equals' => EventCodes::FIXED]],
                ...($new ? [
                    ['id' => 'ticket', 'label' => 'For', 'type' => 'select', 'optionsFrom' => ['url' => '/events/manage/{uid}/codes/tickets']],
                ] : []),
                ['id' => 'max_uses', 'label' => 'How many tickets in all', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit'],
                ['id' => 'max_uses_per_user', 'label' => 'How many for one account', 'type' => 'number', 'min' => 1, 'placeholder' => 'No limit', 'helperText' => '1: the person registering, not their guests.'],
                ['id' => 'valid_until', 'label' => 'Until', 'type' => 'datetime-local'],
                ...($new ? [] : [
                    ['id' => 'status', 'label' => 'On or off', 'type' => 'select', 'required' => true, 'options' => [['value' => 'active', 'label' => 'On'], ['value' => 'inactive', 'label' => 'Off']]],
                ]),
            ],
        ];
    }

    public static function cancelRegistration(): array
    {
        return [
            'endpoint' => '/events/{uid}/register',
            'method' => 'DELETE',
            'submitButtonLabel' => 'Cancel my registration',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'disableSnackbar' => true,
            'fields' => [],
        ];
    }

    /** A feedback form: its name, and open or closed. Saved through the business entity event-feedback-form (FeedbackFormRules). */
    public static function feedbackForm(bool $new): array
    {
        $name = ['id' => 'title', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'placeholder' => 'e.g. Food'];

        return [
            'submitButtonLabel' => $new ? 'Add' : 'Save',
            ...($new ? [] : ['entity' => 'business-entity/'.FeedbackFormRules::FORM]),
            'modes' => $new
                ? ['create' => ['endpoint' => '/api/foundation/v1/business-entity/store/'.FeedbackFormRules::FORM.'?event={uid}', 'method' => 'POST']]
                : ['edit' => ['method' => 'PUT'], 'view' => ['component' => EventTables::FEEDBACK_FORM_DETAILS, 'allowDelete' => false]],
            'fields' => $new ? [$name] : [
                $name,
                ['id' => 'status', 'label' => 'Status', 'type' => 'select', 'required' => true] + MasterList::from(EventFeedbackForm::STATUS_LIST),
            ],
        ];
    }

    /** Someone's feedback, to read or to remove (FeedbackResponseRules). */
    public static function feedbackResponse(): array
    {
        return [
            'entity' => 'event_feedback_responses',
            'modes' => ['view' => ['component' => EventTables::FEEDBACK_RESPONSE_DETAILS, 'allowEdit' => false, 'allowDelete' => true]],
            'fields' => [],
        ];
    }

    public static function questions(): array
    {
        $answers = RatingStyle::answers();
        $types = array_map(fn ($value, $label) => ['value' => $value, 'label' => $label], array_keys($answers), $answers);

        return [
            'endpoint' => '/events/manage/feedback/{uid}/questions',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save questions',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'fields' => [
                [
                    'id' => 'questions',
                    'label' => 'Questions (in the order attendees see them)',
                    'type' => 'repeater',
                    'addLabel' => 'Add question',
                    'fields' => [
                        ['id' => 'title', 'label' => 'Question', 'type' => 'text', 'required' => true, 'maxLength' => 255],
                        ['id' => 'type', 'label' => 'Answer', 'type' => 'select', 'required' => true, 'options' => $types],
                        ['id' => 'required', 'label' => 'Required', 'type' => 'checkbox'],
                        // On a line of its own (styles of manage/feedback-questions).
                        ['id' => 'description', 'label' => 'Description', 'type' => 'text', 'maxLength' => 255],
                    ],
                ],
            ],
        ];
    }

    public static function questionsPreset(): array
    {
        return [
            'endpoint' => '/events/manage/feedback/{uid}/preset',
            'method' => 'PUT',
            'submitButtonLabel' => "Use the event type's question set",
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'fields' => [],
        ];
    }

    /** A feedback form on one page (form schema), else the event's first open one: q{question id} each, then the choices. */
    public static function feedback(Event $event, ?EventFeedbackForm $form = null): array
    {
        $questions = ($form ?? app(EventFeedback::class)->firstOpen($event))?->questions()->get() ?? collect();
        $fields = [...$questions->map(self::feedbackQuestion(...))->all(), ...self::feedbackChoices($event, $questions)];

        return [
            'endpoint' => '/events/{uid}/feedback',
            'method' => 'POST',
            'submitButtonLabel' => 'Send feedback',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'disableSnackbar' => true,
            'fields' => $fields,
        ];
    }

    /** A feedback question as a field: q{its id}; helperText: its description. */
    public static function feedbackQuestion(EventFeedbackQuestion $question): array
    {
        return ['id' => 'q'.$question->id, 'label' => $question->title, 'required' => $question->required] + match ($question->type) {
            EventFeedbackQuestion::TYPE_RATING => ['type' => 'radio', 'options' => array_map(
                fn ($n) => ['value' => (string) $n, 'label' => RatingStyle::label($question->ratingStyle(), $n)],
                range(5, 1)
            )],
            EventFeedbackQuestion::TYPE_YES_NO => ['type' => 'radio', 'options' => [['value' => '1', 'label' => 'Yes'], ['value' => '0', 'label' => 'No']]],
            default => ['type' => 'textarea', 'rows' => 3, 'maxLength' => 2000],
        } + (filled($question->description) ? ['helperText' => $question->description] : []);
    }

    /** What is asked after the questions: whether a comment may go on the event's screen, and with the name and profile image or without. */
    public static function feedbackChoices(Event $event, Collection $questions): array
    {
        $fields = [];
        // Screens: the live feedback wall shows comments only with the person's yes.
        if (app(EventScreens::class)->asksForWall($event) && $questions->contains('type', EventFeedbackQuestion::TYPE_TEXT)) {
            $fields[] = ['id' => 'wall', 'label' => 'Show my comment on the screen at the event', 'type' => 'checkbox'];
            $fields[] = ['id' => 'wall_name', 'label' => 'With my name and profile image', 'type' => 'checkbox', 'showWhen' => ['field' => 'wall', 'equals' => true]];
        }

        return $fields;
    }

    /** The same data with every object's keys in order, to compare JSON whatever its key order. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }

    private static function upsert(string $slug, string $name, array $schema): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }
        // "Ticket" in the app's own word (e.g. "Pass").
        $schema = EventWords::form($schema);

        $json = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $existing = DB::table('form_schemas')->where('slug', $slug)->first(['uid', 'created_at', 'schema', 'name']);
        // Unchanged: nothing to write. Compared
        // as data: MySQL keeps a JSON column in its own spacing and key order, never the same string.
        if ($existing && $existing->name === $name && self::sorted(json_decode((string) $existing->schema, true)) === self::sorted(json_decode($json, true))) {
            return;
        }
        DB::table('form_schemas')->updateOrInsert(['slug' => $slug], [
            ...Author::system(),
            'uid' => $existing->uid ?? Uid::make(),
            'name' => $name,
            'description' => "Event module form ({$slug}); rebuilt by the module",
            'schema' => $json,
            'status' => 'active',
            'created_at' => $existing->created_at ?? now(),
            'updated_at' => now(),
        ]);
    }

    /** Under a guest's "Joining as a member?": who should tick it, in the app's words (e.g. "an alumnus"). */
    private static function guestMemberHelp(string $memberLabel, string $organisation): string
    {
        $label = mb_strtolower(trim($memberLabel)) ?: 'member';
        $article = in_array(mb_substr($label, 0, 1), ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';

        return "Click Yes if this guest is also {$article} {$label}.";
    }

    /** Crew ({uid} = the event, or the crew member): saved through the business entity event-crew (EventCrewRules). */
    public static function crew(bool $new): array
    {
        return [
            'submitButtonLabel' => $new ? 'Add' : 'Save',
            ...($new
                ? []
                : ['entity' => 'business-entity/'.EventCrewRules::CREW]),
            'modes' => $new
                ? ['create' => ['endpoint' => '/api/foundation/v1/business-entity/store/'.EventCrewRules::CREW.'?event={uid}', 'method' => 'POST']]
                : ['edit' => ['method' => 'PUT'], 'view' => ['allowDelete' => true]],
            'fields' => [
                ...($new ? [
                    ['id' => 'contact', 'label' => 'Email or WhatsApp number', 'type' => 'text', 'required' => true, 'maxLength' => 255, 'helperText' => 'A WhatsApp number with its country code, e.g. +91 98765 43210.'],
                    ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'maxLength' => 120, 'helperText' => 'Someone who has an account keeps their own name.'],
                ] : [
                    ['id' => 'name', 'label' => 'Name', 'type' => 'text', 'readonly' => true],
                    ['id' => 'address', 'label' => 'Email or WhatsApp number', 'type' => 'text', 'readonly' => true],
                ]),
                ['id' => 'duties', 'label' => 'What can they do?', 'type' => 'checkbox', 'required' => true, 'optionsFrom' => ['url' => '/events/manage/crew/duties/{uid}']],
            ],
        ];
    }
}
