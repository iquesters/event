<?php

namespace Iquesters\Event\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\EventFeedbackAnswer;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventScreens;
use Iquesters\Event\Support\FeedbackGuard;
use Iquesters\Event\Support\FeedbackPerson;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Services\Entity\EntityRepository;
use Iquesters\Foundation\Services\Records\RecordSaver;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * A feedback form filled in page by page by anyone: email (with the checkbox), mobile, name,
 * then a question on each page, and Submit. Each page is saved at once, so a feedback nobody
 * finished is kept too. What we know already isn't asked: someone signed in, or an email and a
 * mobile that are both the same account's. Only one of them is an account's: the name is asked as
 * for everyone else, or the next page would say who has an account.
 *
 * The activity log has none of this: it would say who gave an anonymous feedback.
 */
class FeedbackFlow
{
    use Loggable;

    /** The pages before the questions, in order; then the questions themselves. */
    public const EMAIL = 'email';

    public const PHONE = 'phone';

    public const NAME = 'name';

    public const QUESTIONS = 'questions';

    private const TABLE = 'event_feedback_responses';

    public function __construct(
        private readonly EventFeedback $feedback,
        private readonly RecordSaver $saver,
        private readonly EntityRepository $records,
    ) {}

    /** The page someone is at; without a response, the first one. */
    public function step(?Authenticatable $user, ?EventFeedbackResponse $response = null): string
    {
        return match (true) {
            blank($response?->email) && blank($user?->email) => self::EMAIL,
            blank($response?->phone) && blank($user?->phone) => self::PHONE,
            $user === null && ! FeedbackPerson::isOneAccount($response) && blank($response->getMeta(EventFeedbackResponse::NAME)) => self::NAME,
            default => self::QUESTIONS,
        };
    }

    /**
     * The first Next: a new response with what its page asked (someone signed in may start with a question).
     *
     * @return array{0: EventFeedbackResponse, 1: string} the response and its key
     *
     * @throws \DomainException the form is closed
     * @throws ValidationException
     */
    public function start(EventFeedbackForm $form, ?Authenticatable $user, Request $request): array
    {
        $this->mustBeOpen($form);
        $step = $this->step($user);
        $typed = $step === self::QUESTIONS ? [] : $this->typed($step, $request->all(), true);
        $key = FeedbackGuard::newKey();

        $record = $this->saver->run(null, 'create', null, $typed, fn (array $typed) => $this->records->create(self::TABLE, $typed + [
            'event_id' => $form->event_id,
            'event_feedback_form_id' => $form->id,
            'user_id' => $user?->getAuthIdentifier(),
        ], FeedbackGuard::visitor($request) + [
            EventFeedbackResponse::KEY_HASH => FeedbackGuard::hash($key),
        ] + ($step === self::QUESTIONS ? [] : [EventFeedbackResponse::CONSENT_AT => now()->toDateTimeString()])));
        static::logInfo('Feedback started', ['form' => $form->uid, 'response' => $record->uid, 'signed_in' => $user !== null]);

        return [$this->fresh($record->uid), $key];
    }

    /**
     * A page before the questions: the email, the mobile or the name (also one changed after Back).
     *
     * @throws \DomainException
     * @throws ValidationException
     */
    public function details(EventFeedbackResponse $response, Request $request): EventFeedbackResponse
    {
        $this->mustBeOpen($response->form);
        $asked = array_values(array_filter([self::EMAIL, self::PHONE, self::NAME], fn (string $field) => $request->has($field)));
        $field = count($asked) === 1 ? $asked[0] : null;
        // Someone signed in is asked only what their account doesn't have, and never their name.
        if ($field === null || ($response->user_id !== null && ($field === self::NAME || filled($response->user?->{$field})))) {
            throw new \DomainException('Nothing to save.');
        }
        $typed = $this->typed($field, $request->all());

        if ($field === self::NAME) {
            if (FeedbackPerson::isOneAccount($response)) {
                throw new \DomainException('Nothing to save.');
            }

            return $this->save($response, [], [EventFeedbackResponse::NAME => $typed['name']]);
        }

        if (filled($response->{$field}) && $response->{$field} !== $typed[$field] && ! FeedbackGuard::mayChangeContact($response)) {
            throw new \DomainException('You changed this too often. Please open the form again.');
        }
        $email = $typed['email'] ?? $response->email;
        $phone = $typed['phone'] ?? $response->phone;
        if ($response->user_id === null && $email && $phone && [$email, $phone] !== [$response->email, $response->phone]) {
            $account = FeedbackGuard::mayLookUp($request) ? FeedbackPerson::account($response->event, $email, $phone) : null;
            $typed['matched_user_id'] = $account?->getKey();
        }

        return $this->save($response, $typed);
    }

    /**
     * The answer to a question, or that it was skipped; an earlier one is replaced.
     *
     * @throws \DomainException
     * @throws ValidationException under "value"
     */
    public function answer(EventFeedbackResponse $response, EventFeedbackQuestion $question, mixed $value, bool $skip): void
    {
        $this->mustBeOpen($response->form);
        if ($this->step($response->user, $response) !== self::QUESTIONS) {
            throw new \DomainException('Please fill in the pages before the questions.');
        }
        if ($skip && $question->required) {
            throw ValidationException::withMessages(['value' => 'Please answer this question.']);
        }
        if (! $skip) {
            Validator::validate(['value' => is_string($value) ? trim($value) : $value], ['value' => ['required', ...EventFeedback::rulesFor($question)]],
                ['value.required' => 'Please answer this question.'], ['value' => 'answer']);
        }

        EventFeedbackAnswer::query()->updateOrCreate(
            ['event_feedback_response_id' => $response->id, 'event_feedback_question_id' => $question->id],
            $skip ? ['rating' => null, 'yes' => null, 'text' => null] : EventFeedback::valuesOf($question, $value),
        );
    }

    /**
     * The last page: finished, and its key is gone.
     *
     * @throws \DomainException
     * @throws ValidationException the required questions without an answer, under q{id}
     */
    public function submit(EventFeedbackResponse $response, bool $wall, bool $wallName): void
    {
        $this->mustBeOpen($response->form);
        if ($this->step($response->user, $response) !== self::QUESTIONS) {
            throw new \DomainException('Please fill in the pages before the questions.');
        }
        $answers = $response->answers()->get()->filter(fn (EventFeedbackAnswer $a) => $a->isGiven())->keyBy('event_feedback_question_id');
        $open = $response->form->questions()->where('required', true)->pluck('id')->reject(fn ($id) => $answers->has($id));
        if ($open->isNotEmpty()) {
            throw ValidationException::withMessages($open->mapWithKeys(fn ($id) => ['q'.$id => 'Please answer this question.'])->all());
        }

        $event = $response->event;
        $wallStatus = $answers->contains(fn (EventFeedbackAnswer $a) => filled($a->text)) ? app(EventScreens::class)->wallStatusFor($event, $wall) : null;
        // Anyone can open this form. Only somebody signed in and registered goes on at once where the
        // event wants that; an organiser always looks first at the comment of anyone else.
        if ($wallStatus !== null && ! ($response->user && app(EventFeedback::class)->attended($response->user, $event))) {
            $wallStatus = EventScreens::WAITING;
        }
        $this->save($response, [
            'wall' => $wallStatus !== null,
            'wall_name' => $wallStatus !== null && $wallName,
            'wall_status' => $wallStatus,
            'completed_at' => now(),
        ]);
        $response->removeMeta(EventFeedbackResponse::KEY_HASH);
        static::logInfo('Feedback finished', ['form' => $response->form->uid, 'response' => $response->uid]);
    }

    /** The fields (a form schema's) of the pages before the questions. The site makes "Terms" and "Privacy Notice" links. */
    public function fields(EventFeedbackForm $form): array
    {
        $organisation = $form->event->organisation?->name;

        return [
            self::EMAIL => [['id' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'maxLength' => 255]],
            self::PHONE => [
                ['id' => 'phone_code', 'label' => 'Country code', 'type' => 'select', 'required' => true, 'default' => Phone::defaultCode(), 'options' => Phone::options()],
                ['id' => 'phone', 'label' => (string) ConfProvider::from(Module::EVENT)->mobile_label, 'type' => 'tel', 'required' => true, 'maxLength' => 25, 'codeField' => 'phone_code'],
            ],
            self::NAME => [['id' => 'name', 'label' => 'Your name', 'type' => 'text', 'required' => true, 'maxLength' => 120]],
            'consent' => [['id' => 'consent', 'label' => 'I agree to the Terms and Privacy Notice.'.($organisation ? " My details are collected on behalf of {$organisation}." : ''), 'type' => 'checkbox', 'required' => true]],
        ];
    }

    /** @return array<string, string> what was typed on this page, tidied: only its own fields */
    private function typed(string $field, array $input, bool $first = false): array
    {
        $data = Validator::validate($input, match ($field) {
            self::EMAIL => ['email' => ['required', 'string', 'max:255', 'email']],
            self::PHONE => ['phone_code' => ['required', 'string', Rule::in(Phone::codes())], 'phone' => ['required', 'string', 'max:25', new MobileNumber]],
            self::NAME => ['name' => ['required', 'string', 'max:120']],
        } + ($first ? ['consent' => ['accepted']] : []), ['consent.accepted' => 'Please tick this to go on.'], ['phone' => 'mobile number']);

        return match ($field) {
            self::EMAIL => ['email' => mb_strtolower(trim($data['email']))],
            self::PHONE => ['phone' => (string) Phone::format($data['phone_code'], $data['phone'])],
            self::NAME => ['name' => trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $data['name']))],
        };
    }

    private function save(EventFeedbackResponse $response, array $values, array $metas = []): EventFeedbackResponse
    {
        $this->saver->run(null, 'update', $response->uid, $values, fn (array $values) => $this->records->update(self::TABLE, $response->uid, $values, $metas));

        return $this->fresh($response->uid);
    }

    private function fresh(string $uid): EventFeedbackResponse
    {
        return EventFeedbackResponse::query()->with(['event.organisation', 'form', 'metas', 'user', 'matchedUser'])->where('uid', $uid)->firstOrFail();
    }

    private function mustBeOpen(EventFeedbackForm $form): void
    {
        if ($closed = $this->feedback->formClosed($form)) {
            throw new \DomainException($closed['text']);
        }
    }
}
