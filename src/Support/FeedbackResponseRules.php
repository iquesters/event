<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * An organiser removes a feedback, e.g. a made-up one (DELETE entity/delete/event_feedback_responses/{uid}),
 * with its answers. Nobody changes what someone else answered, and people send theirs through
 * the public API (Services\FeedbackFlow).
 */
class FeedbackResponseRules implements RecordRules
{
    use Loggable;

    private ?EventFeedbackResponse $response = null;

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        $this->response = $action === 'delete' ? EventFeedbackResponse::query()->with(['event', 'form'])->where('uid', (string) $uid)->first() : null;

        return $this->response?->event !== null && EventAccess::canManageEvent($user, $this->response->event);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        return [];
    }

    /** Not whose it was: it may have been anonymous. */
    public function history(string $action, object $record, RecordHistory $history): void
    {
        $history->say('event.feedback_response_removed', ['event_feedback_responses', (string) $record->uid], [
            'event' => $this->response->event->uid,
            'form' => $this->response->form?->title,
        ], (int) $this->response->event->organisation_id);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Feedback removed', ['event' => $this->response->event->uid, 'response' => $record->uid, 'by' => auth()->id()]);

        return new RecordAnswer(['uid' => $record->uid], 'Removed.');
    }
}
