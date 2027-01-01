<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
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

    /** Why nobody can fill in this form now, or null when they can. */
    public function formClosedReason(EventFeedbackForm $form): ?string
    {
        return match (true) {
            ! $this->isOn($form->event) || ! $form->isOpen() => self::CLOSED,
            ! $form->event->hasStarted() => self::NOT_STARTED,
            ! $form->questions()->exists() => self::CLOSED,
            default => null,
        };
    }

    /** The event's first open form that has questions: on its screen, its event page and in the app. */
    public function firstOpen(Event $event): ?EventFeedbackForm
    {
        return $event->feedbackForms()->where('status', MasterList::id(EventFeedbackForm::STATUS_LIST, EventFeedbackForm::OPEN))->whereHas('questions')->first()
            ?->setRelation('event', $event);
    }

    /** On one page: why the user can't give feedback now, or null when they can. */
    public function closedReason(?Authenticatable $user, Event $event): ?string
    {
        return match (true) {
            ! $this->isOn($event) => self::CLOSED,
            ! $event->hasStarted() => self::NOT_STARTED,
            $user === null => 'Sign in to give feedback.',
            ! $this->attended($user, $event) => 'Only people registered for this event can give feedback.',
            $this->firstOpen($event) === null => self::CLOSED,
            default => null,
        };
    }

    /**
     * The form on one page: every answer at once, to the event's first open form.
     *
     * @param  array<int|string, mixed>  $answers  question id => rating (1-5) | "1"/"0" | text
     * @param  bool  $wall  they agreed to show their comment on the event's screen (Screens)
     * @param  array<string, string>  $visitor  where it came from (FeedbackGuard::visitor())
     *
     * @throws \DomainException when feedback is closed for the user
     * @throws ValidationException
     */
    public function submit(Authenticatable $user, Event $event, array $answers, bool $anonymous = false, bool $wall = false, array $visitor = []): EventFeedbackResponse
    {
        if ($reason = $this->closedReason($user, $event)) {
            throw new \DomainException($reason);
        }

        $form = $this->firstOpen($event);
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

        return DB::transaction(function () use ($user, $event, $form, $questions, $answers, $anonymous, $wallStatus, $visitor) {
            $response = EventFeedbackResponse::create([
                'event_id' => $event->id,
                'event_feedback_form_id' => $form->id,
                'user_id' => $user->getAuthIdentifier(),
                'anonymous' => $anonymous && $event->feedback_anonymous,
                'completed_at' => now(),
            ] + ($wallStatus ? ['wall' => true, 'wall_status' => $wallStatus] : []));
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

    /** The overall rating of all the event's forms and how many finished, for the event page (null: nothing yet). */
    public function summary(Event $event): ?array
    {
        $average = EventFeedbackAnswer::query()
            ->join('event_feedback_responses as r', 'r.id', '=', 'event_feedback_answers.event_feedback_response_id')
            ->where('r.event_id', $event->id)
            ->whereNotNull('r.completed_at')
            ->whereNotNull('event_feedback_answers.rating')
            ->avg('event_feedback_answers.rating');

        return $average === null ? null : ['average' => round((float) $average, 1), 'responses' => $event->feedbackResponses()->finished()->count()];
    }

    private function isOn(Event $event): bool
    {
        return $event->feedback_enabled && $event->status === Event::STATUS_PUBLISHED;
    }

    private function attended(Authenticatable $user, Event $event): bool
    {
        return EventRegistration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->getAuthIdentifier())
            ->where('status', EventRegistration::STATUS_REGISTERED)
            ->exists();
    }
}
