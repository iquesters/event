<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackAnswer;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\MasterList;

/**
 * Feedback and ratings: an event's forms, when one can be filled in, and its results. Anyone may
 * answer page by page without signing in (Services\FeedbackFlow). The form all on one page is for
 * people registered for the event, signed in: this site's event page and the app up to 0.9.
 */
class EventFeedback
{
    private const CLOSED = 'Feedback is not open for this event.';

    private const NOT_STARTED = 'You can give feedback once the event has started.';

    /**
     * Why nobody can fill in this form now, as a title and a sentence for its page; null when they can.
     *
     * @return array{title: string, text: string}|null
     */
    public function formClosed(EventFeedbackForm $form): ?array
    {
        $closed = [
            'title' => 'Feedback is closed',
            'text' => ($form->event->organisation?->name ?? 'The organiser').' is not taking feedback for this event any more. Thank you for wanting to share yours.',
        ];

        return match (true) {
            ! $this->isOn($form->event) || ! $form->isOpen() => $closed,
            ! $form->event->hasStarted() => ['title' => 'Feedback is not open yet', 'text' => self::NOT_STARTED],
            ! $form->questions()->exists() => $closed,
            default => null,
        };
    }

    /** The event's first open form that has questions: on its screen, its event page and in the app. */
    public function firstOpen(Event $event): ?EventFeedbackForm
    {
        return $event->feedbackForms()->where('status', MasterList::id(EventFeedbackForm::STATUS_LIST, EventFeedbackForm::OPEN))->whereHas('questions')->first()
            ?->setRelation('event', $event);
    }

    /** On one page: why the user can't give feedback now, or null when they can. Without a form: the event's first open one. */
    public function closedReason(?Authenticatable $user, Event $event, ?EventFeedbackForm $form = null): ?string
    {
        $form ??= $this->firstOpen($event);

        return match (true) {
            ! $this->isOn($event) => self::CLOSED,
            ! $event->hasStarted() => self::NOT_STARTED,
            $user === null => 'Sign in to give feedback.',
            ! $this->attended($user, $event) => 'Only people registered for this event can give feedback.',
            $form === null => self::CLOSED,
            default => $this->formClosed($form)['text'] ?? null,
        };
    }

    /**
     * The form on one page: every answer at once, to this form, else the event's first open one.
     *
     * @param  array<int|string, mixed>  $answers  question id => rating (1-5) | "1"/"0" | text
     * @param  bool  $wall  they agreed to show their comment on the event's screen (Screens)
     * @param  array<string, string>  $visitor  where it came from (FeedbackGuard::visitor())
     *
     * @throws \DomainException when feedback is closed for the user
     * @throws ValidationException
     */
    public function submit(Authenticatable $user, Event $event, array $answers, bool $anonymous = false, bool $wall = false, array $visitor = [], bool $wallName = false, ?EventFeedbackForm $form = null): EventFeedbackResponse
    {
        $form ??= $this->firstOpen($event);
        if ($reason = $this->closedReason($user, $event, $form)) {
            throw new \DomainException($reason);
        }

        $questions = $form->questions()->get();
        $rules = [];
        $attributes = [];
        foreach ($questions as $question) {
            $key = "answers.{$question->id}";
            $attributes[$key] = $question->title;
            $rules[$key] = [$question->required ? 'required' : 'nullable', ...self::rulesFor($question)];
        }
        Validator::make(['answers' => $answers], $rules, ['answers.*.required' => 'Please answer this question.'], $attributes)->validate();

        // Screens: a comment goes on the wall (or waits for approval) only with their yes.
        $hasComment = $questions->where('type', EventFeedbackQuestion::TYPE_TEXT)->contains(fn ($q) => trim((string) ($answers[$q->id] ?? '')) !== '');
        $wallStatus = $hasComment ? app(EventScreens::class)->wallStatusFor($event, $wall) : null;

        return DB::transaction(function () use ($user, $event, $form, $questions, $answers, $anonymous, $wallStatus, $visitor, $wallName) {
            $wallStatus = $this->checkedFirst($wallStatus, $form, $user);
            $response = EventFeedbackResponse::create([
                'event_id' => $event->id,
                'event_feedback_form_id' => $form->id,
                'user_id' => $user->getAuthIdentifier(),
                'anonymous' => $anonymous && $event->feedback_anonymous,
                'completed_at' => now(),
            ] + ($wallStatus ? ['wall' => true, 'wall_name' => $wallName, 'wall_status' => $wallStatus] : []));
            $response->setMetas($visitor);

            foreach ($questions as $question) {
                $value = $answers[$question->id] ?? null;
                if ($value === null || $value === '') {
                    continue;
                }
                EventFeedbackAnswer::create([
                    'event_feedback_response_id' => $response->id,
                    'event_feedback_question_id' => $question->id,
                ] + self::valuesOf($question, $value));
            }

            return $response;
        });
    }

    /**
     * Anyone can open a form, and again and again. So where comments go on the screen at once, only the first one of
     * somebody signed in and registered does, for each form; an organiser looks at any other first. To be called first
     * in the transaction that saves it: their registration is locked, so two sent at the same moment come one by one.
     */
    public function checkedFirst(?string $wallStatus, EventFeedbackForm $form, ?Authenticatable $user): ?string
    {
        if ($wallStatus !== EventScreens::SHOWN) {
            return $wallStatus;
        }
        $registered = $user !== null && $this->registration($user, $form->event_id)->lockForUpdate()->value('id') !== null;

        return $registered && $form->responses()->where('user_id', $user->getAuthIdentifier())->whereIn('wall_status', [EventScreens::SHOWN, EventScreens::HIDDEN])->doesntExist()
            ? EventScreens::SHOWN
            : EventScreens::WAITING;
    }

    /** @return list<string> what an answer to this question may be */
    public static function rulesFor(EventFeedbackQuestion $question): array
    {
        return match ($question->type) {
            EventFeedbackQuestion::TYPE_RATING => ['integer', 'between:1,5'],
            EventFeedbackQuestion::TYPE_YES_NO => ['boolean'],
            default => ['string', 'max:2000'],
        };
    }

    /** @return array{rating: ?int, yes: ?bool, text: ?string} a checked answer as its row has it */
    public static function valuesOf(EventFeedbackQuestion $question, mixed $value): array
    {
        return [
            'rating' => $question->type === EventFeedbackQuestion::TYPE_RATING ? (int) $value : null,
            'yes' => $question->type === EventFeedbackQuestion::TYPE_YES_NO ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : null,
            'text' => $question->type === EventFeedbackQuestion::TYPE_TEXT ? mb_substr(trim((string) $value), 0, 2000) : null,
        ];
    }

    /**
     * A form's responses with everything the results, the list and the CSV show of them.
     *
     * @param  bool  $registered  only of people registered for the event
     * @return Collection<int, EventFeedbackResponse>
     */
    public function responses(EventFeedbackForm $form, FeedbackPerson $people, bool $registered = false): Collection
    {
        $responses = $form->responses()->with(['answers', 'metas', 'user', 'matchedUser'])->orderBy('created_at')->orderBy('id')->get();

        return $registered ? $responses->filter($people->isRegistered(...))->values() : $responses;
    }

    /**
     * Results: the overall rating (average of all rating answers), and per question the average,
     * spread of 1-5, yes / no counts, or the comments. Answers of feedback nobody finished count
     * too; skipped questions don't.
     */
    public function results(EventFeedbackForm $form, bool $registered = false): array
    {
        $people = FeedbackPerson::at($form->event);
        $responses = $this->responses($form, $people, $registered);
        $given = $responses->flatMap(fn (EventFeedbackResponse $r) => $r->answers
            ->filter(fn (EventFeedbackAnswer $a) => $a->isGiven())
            ->each(fn (EventFeedbackAnswer $a) => $a->setRelation('response', $r)))
            ->groupBy('event_feedback_question_id');
        $ratings = $given->flatten(1)->pluck('rating')->filter();

        return [
            'responses' => $responses->filter(fn (EventFeedbackResponse $r) => $r->isFinished())->count(),
            'unfinished' => $responses->reject(fn (EventFeedbackResponse $r) => $r->isFinished())->count(),
            'overall' => $ratings->isEmpty() ? null : round($ratings->avg(), 1),
            'questions' => $form->questions()->get()->map(function (EventFeedbackQuestion $question) use ($given, $people) {
                $answers = $given->get($question->id) ?? collect();

                return [
                    'question' => $question,
                    'count' => $answers->count(),
                    'average' => $question->type === EventFeedbackQuestion::TYPE_RATING && $answers->isNotEmpty() ? round($answers->avg('rating'), 1) : null,
                    'spread' => $question->type === EventFeedbackQuestion::TYPE_RATING
                        ? collect(range(5, 1))->mapWithKeys(fn ($n) => [$n => $answers->where('rating', $n)->count()])->all()
                        : null,
                    'yes' => $question->type === EventFeedbackQuestion::TYPE_YES_NO ? $answers->where('yes', true)->count() : null,
                    'no' => $question->type === EventFeedbackQuestion::TYPE_YES_NO ? $answers->where('yes', false)->count() : null,
                    'comments' => $question->type === EventFeedbackQuestion::TYPE_TEXT
                        ? $answers->map(fn ($a) => ['text' => $a->text, 'by' => $people->name($a->response)])->values()->all()
                        : [],
                ];
            })->all(),
        ];
    }

    /**
     * The overall rating of all the event's forms and how many gave one, for its page and its screen
     * (null: nothing yet). Only of people registered for it, and for each form only the newest of each
     * person: anyone can answer, under any email and again, so somebody could push what the hall sees.
     * Results has everything.
     */
    public function summary(Event $event): ?array
    {
        return $this->overall($this->counted($event));
    }

    /**
     * For the event's screen: the summary, and the rating of each question that has one, counted the same way.
     *
     * @return array{rating: ?array, questions: list<array{id: int, title: string, average: float, responses: int}>}
     */
    public function forScreen(Event $event): array
    {
        $counted = $this->counted($event);
        $ratings = EventFeedbackAnswer::query()->whereIn('event_feedback_response_id', $counted)->whereNotNull('rating')
            ->groupBy('event_feedback_question_id')->selectRaw('event_feedback_question_id, avg(rating) as average, count(*) as given')
            ->toBase()->get()->keyBy('event_feedback_question_id');

        return [
            'rating' => $this->overall($counted),
            'questions' => EventFeedbackQuestion::query()->whereKey($ratings->keys())->orderBy('id')->get(['id', 'title'])
                ->map(fn (EventFeedbackQuestion $question) => [
                    'id' => $question->id,
                    'title' => $question->title,
                    'average' => round((float) $ratings[$question->id]->average, 1),
                    'responses' => (int) $ratings[$question->id]->given,
                ])->all(),
        ];
    }

    /**
     * One finished response to each form of each person registered for the event: their newest one given
     * signed in, else the newest with their email or mobile (which anyone can type).
     *
     * @return int[]
     */
    private function counted(Event $event): array
    {
        $given = $event->feedbackResponses()->finished()->with('user')
            ->reorder('completed_at')->orderBy('id')
            ->get(['id', 'event_feedback_form_id', 'user_id', 'matched_user_id', 'email', 'phone']);
        if ($given->isEmpty()) {
            return [];
        }
        $people = FeedbackPerson::at($event, $given);

        // The last one of each person stays.
        return $given->filter($people->isRegistered(...))
            ->sortBy(fn (EventFeedbackResponse $response) => $people->signedIn($response) !== null)
            ->keyBy(fn (EventFeedbackResponse $response) => $response->event_feedback_form_id.' '.$people->registered($response))
            ->pluck('id')->values()->all();
    }

    /** @param  int[]  $counted */
    private function overall(array $counted): ?array
    {
        $ratings = EventFeedbackAnswer::query()->whereIn('event_feedback_response_id', $counted)->whereNotNull('rating')
            ->toBase()->selectRaw('avg(rating) as average, count(distinct event_feedback_response_id) as given')->first();

        return (int) $ratings->given === 0 ? null : ['average' => round((float) $ratings->average, 1), 'responses' => (int) $ratings->given];
    }

    private function isOn(Event $event): bool
    {
        return $event->feedback_enabled && $event->status === Event::STATUS_PUBLISHED;
    }

    /** Registered for the event with this account. */
    private function attended(Authenticatable $user, Event $event): bool
    {
        return $this->registration($user, $event->id)->exists();
    }

    private function registration(Authenticatable $user, int $eventId): Builder
    {
        return EventRegistration::query()
            ->where('event_id', $eventId)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', EventRegistration::STATUS_REGISTERED);
    }
}
