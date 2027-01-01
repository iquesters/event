<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Str;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\PublicSite;

/**
 * What the lists Feedback forms and Responses show of a record, ready to read: in its row
 * (record components feedback_form.summary, feedback_response.summary) and opened (….details).
 */
final class FeedbackCard
{
    /** @return array<string, mixed> also the form's own values */
    public static function form(EventFeedbackForm $form): array
    {
        $finished = $form->responses()->finished()->count();
        $unfinished = $form->responses()->whereNull('completed_at')->count();
        $page = fn (string $name) => route('events.manage.feedback.'.$name, $form->uid);

        return [
            'uid' => $form->uid,
            'title' => $form->title,
            'status' => $form->status,
            'status_label' => MasterList::label(EventFeedbackForm::STATUS_LIST, $form->status),
            'status_tone' => $form->isOpen() ? 'active' : 'inactive',
            'finished_label' => (string) $finished,
            'unfinished_label' => (string) $unfinished,
            'finished_note' => $finished.' finished',
            'unfinished_note' => $unfinished.' not finished',
            'link' => PublicSite::route('events.feedback.form', $form->uid),
            'questions_url' => $page('questions'),
            'responses_url' => EventTables::feedbackResponsesUrl($form),
            'results_url' => $page('results'),
            'csv_url' => $finished + $unfinished > 0 ? $page('export') : null,
            'poster_url' => $page('poster'),
        ];
    }

    /** @return array<string, mixed> */
    public static function response(EventFeedbackResponse $response, FeedbackPerson $people): array
    {
        // Someone who hid their name: nothing that says who it is.
        $hidden = $response->anonymous;

        return [
            'uid' => $response->uid,
            'name' => $people->name($response),
            'email' => $hidden ? null : ($response->email ?? $response->user?->email),
            'phone' => $hidden ? null : ($response->phone ?? $response->user?->phone),
            'who_label' => $people->isRegistered($response) ? 'Registered' : 'Guest',
            'verified_label' => match (true) {
                $hidden => null,
                $response->user_id !== null => 'Signed in',
                default => 'Not verified',
            },
            'status_label' => $response->isFinished() ? 'Finished' : 'Not finished',
            'status_tone' => $response->isFinished() ? 'active' : 'inactive',
            'sent_at' => LocalTime::at($response->completed_at ?? $response->created_at)?->format(LocalTime::style('daytime')),
        ];
    }

    /**
     * Opened: also the answers; where it came from only for a super admin.
     *
     * @return array<string, mixed>
     */
    public static function openedResponse(EventFeedbackResponse $response, FeedbackPerson $people, bool $platformAdmin): array
    {
        $answers = $response->answers->keyBy('event_feedback_question_id');

        return self::response($response, $people) + [
            'answers_list' => $response->form?->questions()->get()
                ->filter(fn (EventFeedbackQuestion $q) => $answers->get($q->id)?->isGiven())
                ->map(fn (EventFeedbackQuestion $q) => ['question' => $q->title, 'answer' => self::answer($q, $answers[$q->id])])->values()->all() ?? [],
            'ip_address' => $platformAdmin ? $response->getMeta(EventFeedbackResponse::IP_ADDRESS) : null,
            'user_agent' => $platformAdmin ? $response->getMeta(EventFeedbackResponse::USER_AGENT) : null,
        ];
    }

    private static function answer(EventFeedbackQuestion $question, object $answer): string
    {
        return match ($question->type) {
            EventFeedbackQuestion::TYPE_RATING => Str::repeat('★', (int) $answer->rating).Str::repeat('☆', 5 - (int) $answer->rating),
            EventFeedbackQuestion::TYPE_YES_NO => $answer->yes ? 'Yes' : 'No',
            default => (string) $answer->text,
        };
    }
}
