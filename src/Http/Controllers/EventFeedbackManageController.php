<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Support\CsvCell;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventTables;
use Iquesters\Event\Support\FeedbackCard;
use Iquesters\Event\Support\FeedbackPerson;
use Iquesters\Event\Support\FeedbackPresets;
use Iquesters\Event\Support\RatingStyle;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\PublicSite;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Organisation\Support\OrganisationAccess;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The admin's side of feedback. What the lists of an event's feedback forms and of a form's
 * responses read (generic tables at /list/{table}?event={uid} and ?form={uid}), and for one form
 * its questions, results (and CSV) and QR poster. The forms save through FeedbackFormRules, a
 * response is removed through FeedbackResponseRules.
 */
class EventFeedbackManageController extends Controller
{
    use Loggable;

    public function __construct(private EventFeedback $feedback) {}

    /** The event's feedback forms: their list page (also the address of earlier versions). */
    public function index(Request $request, string $uid): RedirectResponse
    {
        $url = EventTables::feedbackFormsUrl($this->event($request, $uid));
        abort_if($url === null, 404);

        return redirect($url);
    }

    /** The table's rows: every form (an event has few). */
    public function forms(Request $request): JsonResponse
    {
        $uid = $request->query('event');
        $rows = $this->event($request, is_string($uid) ? $uid : '')->feedbackForms()->get()->map(FeedbackCard::form(...))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => count($rows), 'offset' => 0, 'length' => max(1, count($rows))]]);
    }

    public function form(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success(FeedbackCard::form($this->find($request, $uid)));
    }

    /** The table's rows: the feedback given on one form, newest first. */
    public function responses(Request $request): JsonResponse
    {
        $uid = $request->query('form');
        $form = $this->find($request, is_string($uid) ? $uid : '');
        $query = $form->responses()->with(['metas', 'user', 'matchedUser']);
        if (is_string($search = $request->query('search')) && ($search = trim($search)) !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            // Never one without a name: finding it by its name would say whose it is.
            $query->where('anonymous', false)->where(fn ($q) => $q->where('email', 'like', $like)->orWhere('phone', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('metas', fn ($m) => $m->where('meta_key', EventFeedbackResponse::NAME)->where('meta_value', 'like', $like))
                // Not signed in: by the account's name only when the list says it, so of someone registered.
                ->orWhere(fn ($m) => $m->whereHas('matchedUser', fn ($u) => $u->where('name', 'like', $like))
                    ->whereIn('matched_user_id', $form->event->registrations()->where('status', EventRegistration::STATUS_REGISTERED)->whereNotNull('user_id')->select('user_id'))));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        $responses = $query->latest('id')->skip($offset)->take($length)->get();
        $people = FeedbackPerson::at($form->event, $responses);
        $rows = $responses->map(fn (EventFeedbackResponse $r) => FeedbackCard::response($r, $people))->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function response(Request $request, string $uid): JsonResponse
    {
        $response = EventFeedbackResponse::query()->with(['event', 'form', 'answers', 'metas', 'user', 'matchedUser'])->where('uid', $uid)->firstOrFail();
        abort_unless($response->event && EventAccess::canManageEvent($request->user(), $response->event), 404);

        return ApiResponse::success(FeedbackCard::openedResponse($response, FeedbackPerson::at($response->event, collect([$response])), OrganisationAccess::isPlatformAdmin($request->user())));
    }

    public function questions(Request $request, string $uid): View
    {
        $form = $this->find($request, $uid);

        return view('event::manage.feedback-questions', [
            'event' => $form->event,
            'form' => $form,
            'responses' => $form->responses()->count(),
            'most' => $this->mostQuestions(),
            // The repeater's rows (each keeps its id).
            'formData' => ['questions' => $form->questions()->get()
                ->map(fn ($q) => ['id' => $q->id, 'title' => $q->title, 'description' => $q->description, 'type' => RatingStyle::answer($q), 'required' => $q->required])->all()],
        ]);
    }

    /** How many questions a form may have (the super admin's setting, for every organisation). */
    private function mostQuestions(): int
    {
        return (int) ConfProvider::from(Module::EVENT)->feedback_max_questions;
    }

    /** The event type's question set again (replaces the questions). */
    public function preset(Request $request, string $uid): JsonResponse
    {
        $form = $this->find($request, $uid);
        $form->questions()->delete();
        FeedbackPresets::fill($form);
        $this->noteQuestions($form, $request);
        session()->flash('success', 'Questions set from the '.($form->event->type ?: 'general').' set.');

        return response()->json(['success' => true, 'message' => 'Questions replaced.', 'redirect_url' => route('events.manage.feedback.questions', $form->uid)]);
    }

    /**
     * The questions form (repeater) posts here: rows with an id are updated, new
     * rows added, rows no longer sent deleted (with their answers).
     */
    public function saveQuestions(Request $request, string $uid): JsonResponse
    {
        $form = $this->find($request, $uid);
        // A form that has more already (the limit was higher) can still be changed, not grown.
        $most = max($this->mostQuestions(), $form->questions()->count());

        $validated = $request->validate([
            'questions' => ['array', 'max:'.$most],
            'questions.*.id' => ['nullable', 'integer'],
            'questions.*.title' => ['required', 'string', 'max:255'],
            'questions.*.description' => ['nullable', 'string', 'max:255'],
            'questions.*.type' => ['required', Rule::in([...array_keys(RatingStyle::answers()), EventFeedbackQuestion::TYPE_RATING])],
            'questions.*.required' => ['nullable', 'boolean'],
        ], ['questions.*.title.required' => 'Write the question.', 'questions.max' => "A feedback form can have at most {$most} questions."]);

        $existing = $form->questions()->get()->keyBy('id');
        $kept = [];
        $sort = 0;
        foreach ($validated['questions'] ?? [] as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $values = RatingStyle::columns($row['type']) + [
                'title' => $title,
                'description' => trim((string) ($row['description'] ?? '')) ?: null,
                'required' => ! empty($row['required']),
                'sort' => $sort += 10,
            ];
            $question = isset($row['id']) && $existing->has((int) $row['id'])
                ? tap($existing[(int) $row['id']])->update($values)
                : $form->questions()->create($values + ['event_id' => $form->event_id]);
            $kept[] = $question->id;
        }
        $form->questions()->whereNotIn('id', $kept)->delete();
        $this->noteQuestions($form, $request);

        return response()->json(['success' => true, 'message' => 'Questions saved.']);
    }

    public function results(Request $request, string $uid): View
    {
        $form = $this->find($request, $uid);
        $registered = $this->onlyRegistered($request);

        return view('event::manage.feedback-results', ['event' => $form->event, 'form' => $form, 'registered' => $registered, 'results' => $this->feedback->results($form, $registered)]);
    }

    /** One row per response, one column per question. */
    public function export(Request $request, string $uid): StreamedResponse
    {
        $form = $this->find($request, $uid);
        $people = FeedbackPerson::at($form->event);
        $questions = $form->questions()->get();
        $responses = $this->feedback->responses($form, $people, $this->onlyRegistered($request));
        ActivityLog::record('event.list_downloaded', $form->event, ['list' => 'Feedback', 'rows' => $responses->count()]);
        static::logInfo('Feedback downloaded', ['event' => $form->event->uid, 'form' => $form->uid, 'rows' => $responses->count(), 'by' => $request->user()->id]);

        return response()->streamDownload(function () use ($questions, $responses, $people) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Name', 'Email', 'Mobile', 'Registered', 'Verified', 'Status', 'When', ...$questions->map(fn ($q) => CsvCell::text($q->title))->all()], ',', '"', '');
            foreach ($responses as $response) {
                $row = FeedbackCard::response($response, $people);
                $answers = $response->answers->keyBy('event_feedback_question_id');
                fputcsv($out, [
                    CsvCell::text($row['name']),
                    CsvCell::text($row['email']),
                    // A checked number, as we write it: its "+" stays.
                    (string) $row['phone'],
                    $row['who_label'],
                    (string) $row['verified_label'],
                    $row['status_label'],
                    LocalTime::format($response->completed_at ?? $response->created_at, 'Y-m-d H:i'),
                    ...$questions->map(function ($q) use ($answers) {
                        $a = $answers->get($q->id);

                        return match (true) {
                            ! $a?->isGiven() => '',
                            $q->type === EventFeedbackQuestion::TYPE_RATING => $a->rating,
                            $q->type === EventFeedbackQuestion::TYPE_YES_NO => $a->yes ? 'Yes' : 'No',
                            default => CsvCell::text($a->text),
                        };
                    })->all(),
                ], ',', '"', '');
            }
            fclose($out);
        }, $form->event->slug.'-feedback.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** A printable poster with a QR code to the feedback form (print, or save as PDF). */
    public function poster(Request $request, string $uid): View
    {
        $form = $this->find($request, $uid);

        return view('event::manage.feedback-poster', ['event' => $form->event, 'form' => $form, 'url' => PublicSite::route('events.feedback.form', $form->uid)]);
    }

    private function onlyRegistered(Request $request): bool
    {
        return $request->query('people') === 'registered';
    }

    private function noteQuestions(EventFeedbackForm $form, Request $request): void
    {
        ActivityLog::record('event.feedback_questions_changed', $form, ['event' => $form->event->uid, 'questions' => $form->questions()->pluck('title')->all()], (int) $form->event->organisation_id);
        static::logInfo('Feedback questions changed', ['event' => $form->event->uid, 'form' => $form->uid, 'by' => $request->user()->id]);
    }

    private function find(Request $request, string $uid): EventFeedbackForm
    {
        $form = EventFeedbackForm::query()->with('event.organisation')->where('uid', $uid)->firstOrFail();
        abort_unless($form->event && EventAccess::canManageEvent($request->user(), $form->event), 404);

        return $form;
    }

    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
