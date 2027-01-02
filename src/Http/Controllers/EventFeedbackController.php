<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventFeedback;
use Iquesters\Event\Support\EventForms;
use Iquesters\Event\Support\FeedbackGuard;

/**
 * The attendee's side on this site: a feedback form on one page, signed in. {uid} is the form's, or
 * the event's for its first open form.
 */
class EventFeedbackController extends Controller
{
    public function __construct(private EventFeedback $feedback) {}

    /** A feedback form's own address, /feedback/{uid}, when this site has no separate public site. */
    public function open(string $uid): RedirectResponse
    {
        return redirect()->route('events.feedback.show', $uid);
    }

    public function show(Request $request, string $uid): View
    {
        [$event, $form] = $this->find($request, $uid);

        return view('event::feedback.form', [
            'event' => $event,
            'formId' => EventForms::feedbackSlug($form ?? $event),
            'uid' => ($form ?? $event)->uid,
            'closedReason' => $this->feedback->closedReason($request->user(), $event, $form),
        ]);
    }

    /** The form (form schema event-feedback-{uid}) posts here: q{question id} => answer. */
    public function store(Request $request, string $uid): JsonResponse
    {
        [$event, $form] = $this->find($request, $uid);
        $form ??= $this->feedback->firstOpen($event);
        $answers = [];
        foreach ($form?->questions()->pluck('id') ?? [] as $id) {
            $answers[$id] = $request->input('q'.$id);
        }

        try {
            $this->feedback->submit($request->user(), $event, $answers, $request->boolean('anonymous'), $request->boolean('wall'), FeedbackGuard::visitor($request), $request->boolean('wall_name'), $form);
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (ValidationException $e) {
            // Errors under the form's fields: answers.{id} is q{id} there.
            $errors = collect($e->errors())->mapWithKeys(fn ($m, $k) => [preg_replace('/^answers\.(\d+)$/', 'q$1', $k) => $m])->all();

            return response()->json(['success' => false, 'message' => 'Please check the highlighted questions.', 'errors' => $errors], 422);
        }

        session()->flash('success', 'Thank you for your feedback.');

        return response()->json(['success' => true, 'message' => 'Thank you for your feedback.', 'redirect_url' => route('events.show', $event->uid)]);
    }

    /** @return array{0: Event, 1: ?EventFeedbackForm} the event, and the form when the address has the form's uid */
    private function find(Request $request, string $uid): array
    {
        $form = EventFeedbackForm::query()->with('event.organisation')->where('uid', $uid)->first();
        $event = $form?->event ?? Event::query()->with('organisation')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canSee($request->user(), $event), 404);

        return [$event, $form];
    }
}
