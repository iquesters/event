<?php

namespace Iquesters\Event\Http\Controllers\Api;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackAnswer;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Services\FeedbackFlow;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\FeedbackGuard;
use Iquesters\Event\Support\FeedbackPerson;
use Iquesters\Foundation\System\Http\ApiResponse;

/**
 * A feedback form for anyone, page by page (Services\FeedbackFlow). No sign-in needed; someone
 * signed in isn't asked what their account has.
 *
 *   GET   /public/feedback/{form}                            the form ({form}: also an event, for its first open one)
 *   POST  /public/feedback/{form}/responses                  the first page: gives the response's uid and token
 *   GET   /public/feedback/responses/{uid}                   where they were (the page was opened again)
 *   PATCH /public/feedback/responses/{uid}                   mobile, name (or the email again)
 *   PUT   /public/feedback/responses/{uid}/answers/{question}  {value} or {skip: true}
 *   POST  /public/feedback/responses/{uid}/submit            {wall?}
 *
 * The calls for a response need its token in the header X-Feedback-Token.
 */
class PublicFeedbackApiController extends Controller
{
    private const GONE = 'Please open the feedback form again.';

    public function __construct(private readonly FeedbackFlow $flow, private readonly EventFeedback $feedback) {}

    public function show(Request $request, string $uid): JsonResponse
    {
        $form = $this->form($uid);
        if (! $form) {
            return ApiResponse::notFound('This feedback form was not found.');
        }
        $user = $this->viewer($request);
        $closed = $this->feedback->formClosed($form);
        $questions = $form->questions()->get();

        return ApiResponse::success([
            'form' => $form->uid,
            'title' => $form->title,
            'event' => ['uid' => $form->event->uid, 'title' => $form->event->title, 'organisation' => $form->event->organisation?->name, 'cover_url' => $form->event->coverUrl()],
            'open' => $closed === null,
            'reason_title' => $closed['title'] ?? null,
            'reason' => $closed['text'] ?? null,
        ] + ($closed !== null ? [] : [
            'step' => $this->flow->step($user),
            'name' => $user?->name,
            'pages' => $this->flow->fields($form),
            'questions' => $questions->map(fn (EventFeedbackQuestion $q) => [
                'id' => $q->id,
                'type' => $q->type,
                // How a rating looks: stars, emoji, numbers or words (its options have the labels).
                'rating_style' => $q->type === EventFeedbackQuestion::TYPE_RATING ? $q->ratingStyle() : null,
                'required' => $q->required,
                'field' => ['id' => 'value'] + EventForms::feedbackQuestion($q),
            ])->all(),
            'last' => EventForms::feedbackChoices($form->event, $questions),
        ]), 'Feedback.');
    }

    public function start(Request $request, string $uid): JsonResponse
    {
        $form = $this->form($uid);
        if (! $form) {
            return ApiResponse::notFound('This feedback form was not found.');
        }

        return $this->answered($request, function () use ($request, $form) {
            [$response, $key] = $this->flow->start($form, $this->viewer($request), $request);

            return ApiResponse::created($this->state($response) + ['token' => $key], 'Saved.');
        });
    }

    public function resume(Request $request, string $uid): JsonResponse
    {
        $response = FeedbackGuard::find($request, $uid);

        return $response ? ApiResponse::success($this->state($response), 'Feedback.') : ApiResponse::notFound(self::GONE);
    }

    public function details(Request $request, string $uid): JsonResponse
    {
        return $this->mine($request, $uid, fn (EventFeedbackResponse $response) => ApiResponse::success($this->state($this->flow->details($response, $request)), 'Saved.'));
    }

    public function answer(Request $request, string $uid, string $question): JsonResponse
    {
        return $this->mine($request, $uid, function (EventFeedbackResponse $response) use ($request, $question) {
            // Only a question of this form.
            $asked = $response->form->questions()->whereKey((int) $question)->first();
            if (! $asked) {
                return ApiResponse::notFound('This question is no longer there. '.self::GONE);
            }
            $this->flow->answer($response, $asked, $request->input('value'), $request->boolean('skip'));

            return ApiResponse::success(['uid' => $response->uid], 'Saved.');
        });
    }

    public function submit(Request $request, string $uid): JsonResponse
    {
        return $this->mine($request, $uid, function (EventFeedbackResponse $response) use ($request) {
            $this->flow->submit($response, $request->boolean('wall'), $request->boolean('wall_name'));

            return ApiResponse::success(null, 'Thank you for your feedback.');
        });
    }

    /** Where someone is: the page, the name for the greeting, and their answers so far (null: skipped). */
    private function state(EventFeedbackResponse $response): array
    {
        return [
            'uid' => $response->uid,
            'form' => $response->form->uid,
            'step' => $this->flow->step($response->user, $response),
            'name' => FeedbackPerson::known($response),
            'answers' => (object) $response->answers()->get()->mapWithKeys(fn (EventFeedbackAnswer $a) => [
                $a->event_feedback_question_id => $a->rating ?? ($a->yes === null ? $a->text : ($a->yes ? '1' : '0')),
            ])->map(fn ($value) => $value === null ? null : (string) $value)->all(),
        ];
    }

    /** With the visitor's own response; without its token it isn't there. */
    private function mine(Request $request, string $uid, callable $work): JsonResponse
    {
        $response = FeedbackGuard::find($request, $uid);

        return $response && $response->form ? $this->answered($request, fn () => $work($response)) : ApiResponse::notFound(self::GONE);
    }

    private function answered(Request $request, callable $work): JsonResponse
    {
        if (FeedbackGuard::refuses($request)) {
            return ApiResponse::validationError([], 'This could not be saved.');
        }
        try {
            return $work();
        } catch (\DomainException $e) {
            return ApiResponse::validationError([], $e->getMessage());
        } catch (ValidationException $e) {
            return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first());
        }
    }

    /** A form of a published event, by its own uid or the event's (older posters have the event's address). */
    private function form(string $uid): ?EventFeedbackForm
    {
        $form = EventFeedbackForm::query()->with('event.organisation')->where('uid', $uid)->first();
        if (! $form && $event = Event::query()->with('organisation')->where('uid', $uid)->first()) {
            $form = $this->feedback->firstOpen($event) ?? $event->feedbackForms()->first()?->setRelation('event', $event);
        }

        return $form?->event?->status === Event::STATUS_PUBLISHED ? $form : null;
    }

    private function viewer(Request $request): ?Authenticatable
    {
        return $request->user() ?? (config('auth.guards.sanctum') ? $request->user('sanctum') : null);
    }
}
