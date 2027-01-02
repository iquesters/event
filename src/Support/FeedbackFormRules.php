<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * An event's admin adds a feedback form, or changes its name or whether it is open: the business
 * entity event-feedback-form (POST business-entity/store/event-feedback-form?event={uid}; PUT
 * …/{form}). A new one is open and starts with the questions of the event's type.
 */
class FeedbackFormRules implements RecordRules
{
    use Loggable;

    /** The business entity (database/business-entities). */
    public const FORM = 'event-feedback-form';

    private ?Event $event = null;

    private ?EventFeedbackForm $form = null;

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        if ($action === 'create') {
            $this->event = is_string($input['event'] ?? null) ? Event::query()->where('uid', $input['event'])->first() : null;
        } else {
            $this->form = EventFeedbackForm::query()->with('event')->where('uid', (string) $uid)->first();
            $this->event = $this->form?->event;
        }

        return $this->event && $action !== 'delete' && EventAccess::canManageEvent($user, $this->event);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        $data = Validator::validate($input, ['title' => ['required', 'string', 'max:255']] + ($action === 'create' ? [] : [
            'status' => ['required', Rule::in(MasterList::keys(EventFeedbackForm::STATUS_LIST))],
        ]), [], ['title' => 'name']);
        $title = trim($data['title']);

        return $action === 'create' ? [
            'form__event_id' => $this->event->id,
            'form__title' => $title,
            'form__status' => EventFeedbackForm::OPEN,
            'form__sort' => (int) $this->event->feedbackForms()->max('sort') + 10,
            'questions' => FeedbackPresets::rows($this->event),
        ] : ['form__title' => $title, 'form__status' => $data['status']];
    }

    public function history(string $action, object $record, RecordHistory $history): void
    {
        $now = EventFeedbackForm::query()->where('uid', $record->uid)->firstOrFail();
        $changes = $action === 'create' ? ['title' => $now->title] : EventActivity::changes([
            'title' => [$this->form->title, $now->title],
            'status' => [$this->form->status, $now->status],
        ]);
        $history->say('event.feedback_form_'.($action === 'create' ? 'created' : 'changed'), ['event_feedback_forms', (string) $record->uid], ['event' => $this->event->uid] + $changes, (int) $this->event->organisation_id);
    }

    public function saved(string $action, object $record): mixed
    {
        static::logInfo('Feedback form '.($action === 'create' ? 'added' : 'changed'), ['event' => $this->event->uid, 'form' => $record->uid, 'by' => auth()->id()]);
        $form = EventFeedbackForm::query()->with('event')->where('uid', $record->uid)->firstOrFail();

        return new RecordAnswer(FeedbackCard::form($form), $action === 'create' ? "{$form->title} added." : 'Saved.');
    }
}
