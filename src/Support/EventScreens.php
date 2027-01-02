<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventScreenSlide;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Screens (feature pack): a screen for the hall, opened on any browser at
 * /screen/{key} (no sign-in: the long key is the address). It shows the
 * organisers' slides, the live feedback wall (comments people agreed to show,
 * approved first if the organisers want), the rating so far, and a QR code
 * to give feedback.
 *
 * Settings are the event's "screen" (form schema event-screen); each comment
 * on the wall is a feedback response with wall_status waiting|shown|hidden
 * (form schema event-wall-post, generic table event-wall).
 */
class EventScreens
{
    use Loggable;

    public const WAITING = 'waiting';

    public const SHOWN = 'shown';

    public const HIDDEN = 'hidden';

    public const STATUSES = [self::WAITING => 'Waiting for approval', self::SHOWN => 'On the screen', self::HIDDEN => 'Hidden'];

    public const THEMES = ['dark' => 'Dark (a dim hall)', 'light' => 'Light (a bright room)'];

    public const DEFAULTS = ['message' => null, 'slides' => [], 'wall' => true, 'approve' => true, 'rating' => true, 'qr' => true, 'seconds' => 10, 'theme' => 'dark'];

    /** The newest comments the screen goes through. */
    public const WALL_SIZE = 30;

    /** The organisers' settings (form schema event-screen; {uid} = the event). */
    public static function form(): array
    {
        $wall = ['field' => 'wall', 'equals' => true];
        // Not for crew: the page says who it is (EventScreenController::manage()).
        $manages = ['field' => 'manages', 'equals' => true];

        return [
            'endpoint' => '/events/manage/{uid}/screen',
            'method' => 'PUT',
            'submitButtonLabel' => 'Save',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false, 'allowDelete' => false]],
            'fields' => [
                ['id' => 'shows', 'type' => 'section', 'label' => 'What the screen shows', 'description' => 'It goes round the slides, then the feedback wall, again and again. Open it on the hall\'s computer or TV browser and press F11 for full screen.'],
                ['id' => 'message', 'label' => 'Welcome line', 'type' => 'text', 'maxLength' => 120, 'placeholder' => 'e.g. Welcome to the Annual Meet!', 'helperText' => 'Always at the top. Empty: the event\'s name.'],
                ['id' => 'wall', 'label' => 'The live feedback wall', 'type' => 'checkbox', 'default' => true, 'helperText' => 'Comments people chose to show on the screen when they gave feedback.'],
                ['id' => 'approve', 'showWhen' => $wall, 'label' => 'Approve each comment before it shows', 'type' => 'checkbox', 'default' => true],
                ['id' => 'rating', 'label' => 'The rating so far', 'type' => 'checkbox', 'default' => true],
                ['id' => 'qr', 'label' => 'A QR code to give feedback', 'type' => 'checkbox', 'default' => true],
                ['id' => 'seconds', 'label' => 'Seconds on each slide', 'type' => 'number', 'min' => 5, 'max' => 120, 'default' => 10],
                ['id' => 'theme', 'label' => 'Colours', 'type' => 'select', 'default' => 'dark', 'options' => array_map(fn ($v, $l) => ['value' => $v, 'label' => $l], array_keys(self::THEMES), self::THEMES)],
                ['id' => 'slides_section', 'type' => 'section', 'label' => 'Slides', 'description' => 'Short notices: the programme, where lunch is, thank-yous to sponsors.'],
                [
                    'id' => 'slides',
                    'label' => 'Slides',
                    'type' => 'repeater',
                    'rowLabel' => 'Slide',
                    'addLabel' => 'Add slide',
                    'fields' => [
                        ['id' => 'title', 'label' => 'Heading', 'type' => 'text', 'required' => true, 'maxLength' => 80],
                        ['id' => 'text', 'label' => 'Text', 'type' => 'textarea', 'rows' => 3, 'maxLength' => 400],
                    ],
                ],
                ['id' => 'address_section', 'type' => 'section', 'label' => 'The screen\'s address', 'showWhen' => $manages],
                ['id' => 'new_key', 'showWhen' => $manages, 'label' => 'Make a new address (the old one stops working)', 'type' => 'checkbox', 'helperText' => 'If the address got out: anyone with it can see the screen.'],
            ],
        ];
    }

    /** One comment on the wall: show it or hide it (form schema event-wall-post; {uid} = the feedback). */
    public static function postForm(): array
    {
        return [
            'submitButtonLabel' => 'Save',
            'modes' => [
                'edit' => ['endpoint' => '/events/manage/screen/posts/{uid}', 'method' => 'PUT', 'allowDelete' => false],
                'view' => ['allowDelete' => false],
            ],
            'fields' => [
                ['id' => 'text', 'label' => 'Comment', 'type' => 'textarea', 'rows' => 3, 'readonly' => true],
                ['id' => 'who', 'label' => 'From', 'type' => 'text', 'readonly' => true],
                ['id' => 'wall_status', 'label' => 'On the screen', 'type' => 'radio', 'required' => true, 'options' => [
                    ['value' => self::SHOWN, 'label' => 'Show it'],
                    ['value' => self::HIDDEN, 'label' => 'Hide it'],
                ]],
            ],
        ];
    }

    public static function installed(): bool
    {
        static $installed = null;

        return $installed ??= Schema::hasColumn('events', 'screen_key');
    }

    /** The event has a screen (the pack ticked). */
    public function isOn(Event $event): bool
    {
        return self::installed() && EventFeatures::on($event, EventFeatures::SCREENS);
    }

    /**
     * The event's screen_* columns and its slides.
     *
     * @return array{message: ?string, slides: array, wall: bool, approve: bool, rating: bool, qr: bool, seconds: int, theme: string}
     */
    public function settings(Event $event): array
    {
        $slides = $event->exists
            ? $event->screenSlides->map(fn (EventScreenSlide $slide) => ['title' => $slide->title, 'text' => $slide->text])->values()->all()
            : [];

        return [
            'message' => $event->screen_message,
            'slides' => $slides,
            'wall' => (bool) ($event->screen_wall ?? self::DEFAULTS['wall']),
            'approve' => (bool) ($event->screen_approve ?? self::DEFAULTS['approve']),
            'rating' => (bool) ($event->screen_rating ?? self::DEFAULTS['rating']),
            'qr' => (bool) ($event->screen_qr ?? self::DEFAULTS['qr']),
            'seconds' => (int) ($event->screen_seconds ?: self::DEFAULTS['seconds']),
            'theme' => isset(self::THEMES[$event->screen_theme ?? '']) ? $event->screen_theme : self::DEFAULTS['theme'],
        ];
    }

    /** The screen's address, made the first time it is asked for. */
    public function url(Event $event): string
    {
        return route('events.screen', $this->key($event));
    }

    /** The key in the address of the event's screens, also of other modules (/screen/{key}/…). */
    public function key(Event $event): string
    {
        if (! $event->screen_key) {
            // Asked for twice at the same moment: the first key made is the one both get.
            Event::query()->whereKey($event->id)->whereNull('screen_key')->toBase()->update(['screen_key' => Str::random(32)]);
            $event->setAttribute('screen_key', Event::query()->whereKey($event->id)->value('screen_key'))->syncOriginalAttribute('screen_key');
        }

        return $event->screen_key;
    }

    /** The event whose screen has this key: a published one with the pack ticked; null: there is no such screen. */
    public function byKey(string $key): ?Event
    {
        $event = self::installed() ? Event::query()->with('organisation')->where('screen_key', $key)->first() : null;

        return $event && $event->status !== Event::STATUS_DRAFT && $this->isOn($event) ? $event : null;
    }

    /** The settings form's values. */
    public function formData(Event $event): array
    {
        return $this->settings($event) + ['new_key' => false];
    }

    public function rules(): array
    {
        return [
            'message' => ['nullable', 'string', 'max:120'],
            'wall' => ['nullable', 'boolean'],
            'approve' => ['nullable', 'boolean'],
            'rating' => ['nullable', 'boolean'],
            'qr' => ['nullable', 'boolean'],
            'seconds' => ['nullable', 'integer', 'min:5', 'max:120'],
            'theme' => ['nullable', Rule::in(array_keys(self::THEMES))],
            'slides' => ['nullable', 'array', 'max:20'],
            'slides.*.title' => ['required', 'string', 'max:80'],
            'slides.*.text' => ['nullable', 'string', 'max:400'],
            'new_key' => ['nullable', 'boolean'],
        ];
    }

    public function save(Event $event, array $data, int $by): Event
    {
        $slides = array_values(array_map(fn ($s) => ['title' => trim((string) $s['title']), 'text' => trim((string) ($s['text'] ?? '')) ?: null], $data['slides'] ?? []));
        $changes = [
            'screen_message' => trim((string) ($data['message'] ?? '')) ?: null,
            'screen_wall' => filter_var($data['wall'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'screen_approve' => filter_var($data['approve'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'screen_rating' => filter_var($data['rating'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'screen_qr' => filter_var($data['qr'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'screen_seconds' => (int) ($data['seconds'] ?? self::DEFAULTS['seconds']) ?: self::DEFAULTS['seconds'],
            'screen_theme' => $data['theme'] ?? self::DEFAULTS['theme'],
            'updated_by' => $by,
        ];
        if (filter_var($data['new_key'] ?? false, FILTER_VALIDATE_BOOLEAN) || ! $event->screen_key) {
            $changes['screen_key'] = Str::random(32);
        }
        $old = clone $event;
        DB::transaction(function () use ($event, $changes, $slides) {
            $event->forceFill($changes)->save();
            // The slides in their new order (a list of its own: event_screen_slides).
            EventScreenSlide::query()->where('event_id', $event->id)->delete();
            foreach ($slides as $sort => $slide) {
                EventScreenSlide::create($slide + ['event_id' => $event->id, 'sort' => $sort]);
            }
        });
        $event->unsetRelation('screenSlides');
        EventActivity::eventChanged($event, $old, [...array_keys($event->getChanges()), 'screen'], $by);
        static::logInfo('Event screen saved', ['event' => $event->uid, 'new_address' => isset($changes['screen_key']), 'by' => $by]);

        return $event;
    }

    /** Feedback given: with the person's yes, its comment waits for approval or goes straight on (the event's choice). */
    public function wallStatusFor(Event $event, bool $agreed): ?string
    {
        if (! $agreed || ! $this->isOn($event) || ! $this->settings($event)['wall']) {
            return null;
        }

        return $this->settings($event)['approve'] ? self::WAITING : self::SHOWN;
    }

    /** The feedback form asks "show my comment on the screen" (the wall is on and there is a comment to show). */
    public function asksForWall(Event $event): bool
    {
        return $this->isOn($event) && $this->settings($event)['wall'];
    }

    /** What the screen shows now (GET /screen/{key}/data, every few seconds). */
    public function data(Event $event): array
    {
        $settings = $this->settings($event);
        $ratings = $settings['rating'] ? app(EventFeedback::class)->forScreen($event) : ['rating' => null, 'questions' => []];

        return [
            'title' => $event->title,
            'organisation' => $event->organisation?->name,
            'when' => $event->localStart()->format(\Iquesters\Foundation\Support\LocalTime::style('long')),
            'message' => $settings['message'] ?? $event->title,
            'theme' => $settings['theme'],
            'seconds' => $settings['seconds'],
            'slides' => $settings['slides'],
            'wall' => $settings['wall'] ? $this->wallPosts($event) : [],
            ...$ratings,
            'feedback_url' => $settings['qr'] && $event->feedback_enabled && ($form = app(EventFeedback::class)->firstOpen($event)) ? PublicSite::route('events.feedback.form', $form->uid) : null,
        ];
    }

    /** @return array<int, array{uid: string, text: string, who: string, named: bool, picture: ?string, rating: ?float}> the newest comments on the screen */
    public function wallPosts(Event $event): array
    {
        return $this->posts($event)->where('wall_status', self::SHOWN)->latest('id')->take(self::WALL_SIZE)->get()
            ->map(fn (EventFeedbackResponse $r) => $this->post($r))
            ->filter(fn (array $p) => $p['text'] !== '')
            ->values()->all();
    }

    /** The comments people agreed to show (the organisers' table). */
    public function posts(Event $event)
    {
        return EventFeedbackResponse::query()
            ->where('event_id', $event->id)
            ->where('wall', true)
            ->whereNotNull('wall_status')
            ->with([...(method_exists(UserModel::name(), 'metas') ? ['user.metas', 'matchedUser.metas'] : ['user', 'matchedUser']), 'metas', 'answers']);
    }

    /** One comment: its words (the text answers), who and their picture (when they said so) and their rating. */
    public function post(EventFeedbackResponse $response): array
    {
        $answers = $response->answers;
        $ratings = $answers->pluck('rating')->filter();
        $named = ! $response->anonymous && $response->wall_name;

        return [
            'uid' => $response->uid,
            'text' => $answers->pluck('text')->filter()->map(fn ($t) => trim($t))->implode("\n"),
            'who' => $named ? (FeedbackPerson::known($response) ?? 'Someone') : FeedbackPerson::ANONYMOUS,
            'named' => $named,
            'picture' => $named ? FeedbackPerson::picture($response) : null,
            'rating' => $ratings->isEmpty() ? null : round($ratings->avg(), 1),
        ];
    }

    /** A row of the organisers' table (also the form's values). */
    public function row(EventFeedbackResponse $response): array
    {
        $post = $this->post($response);

        return $post + [
            'rating_label' => $post['rating'] === null ? '—' : $post['rating'].' ★',
            'wall_status' => $response->wall_status,
            'wall_label' => self::STATUSES[$response->wall_status] ?? '—',
            'sent_at' => \Iquesters\Foundation\Support\LocalTime::at($response->created_at)?->format(\Iquesters\Foundation\Support\LocalTime::style('daytime')),
        ];
    }

    public function setStatus(EventFeedbackResponse $response, string $status, int $by): EventFeedbackResponse
    {
        $response->forceFill(['wall_status' => $status])->save();
        static::logInfo('Feedback wall comment '.$status, ['feedback' => $response->uid, 'by' => $by]);

        return $response;
    }
}
