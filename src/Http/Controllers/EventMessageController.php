<?php

namespace Iquesters\Event\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Support\EventAccess;
use Iquesters\Event\Support\EventMessage;
use Iquesters\Event\Support\EventReminder;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The window "Send message" of the Attendees page (form schema event-message):
 *   GET  /events/manage/{uid}/message/channels  its choices of channels
 *   GET  /events/manage/{uid}/message/people    its list of people
 *   POST /events/manage/{uid}/message/preview   the message as people get it; sends nothing
 *   POST /events/manage/{uid}/message           sends it
 */
class EventMessageController extends Controller
{
    use Loggable;

    public function channels(Request $request, string $uid): JsonResponse
    {
        return response()->json(['success' => true, 'data' => EventMessage::channels($this->event($request, $uid))]);
    }

    public function people(Request $request, string $uid): JsonResponse
    {
        return response()->json(['success' => true, 'data' => EventMessage::people($this->event($request, $uid))]);
    }

    public function preview(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $data = EventMessage::preview(
            $event,
            self::line($request->input('subject')),
            mb_substr(self::text($request->input('message')), 0, EventMessage::MAX),
            self::list($request->input('by')),
            $request->input('to') === EventMessage::TO_CHOSEN ? EventMessage::chosen($event, self::list($request->input('people'))) : null,
            $request->input('to') === EventMessage::TO_ME ? $request->user() : null,
        );

        return response()->json(['success' => true, 'data' => ['html' => view('event::manage.partials.message-preview', $data)->render()]]);
    }

    public function store(Request $request, string $uid): JsonResponse
    {
        $event = $this->event($request, $uid);
        $open = EventMessage::possible($event) ? EventMessage::open($event) : [];
        if (! $open) {
            return response()->json(['success' => false, 'message' => 'Nothing was sent: messages are switched off, or nobody can get one now.'], 422);
        }
        $by = self::list($request->input('by'));
        $email = in_array(EventMessage::EMAIL, $by, true);
        $short = array_diff($by, [EventMessage::EMAIL]) !== [];
        $data = $request->validate([
            'by' => ['required', 'array'],
            'by.*' => [Rule::in($open)],
            'to' => ['required', Rule::in([EventMessage::TO_ME, EventMessage::TO_EVERYONE, EventMessage::TO_CHOSEN])],
            'people' => ['exclude_unless:to,'.EventMessage::TO_CHOSEN, 'required', 'array', 'max:10000'],
            'people.*' => ['string', 'max:40'],
            'subject' => [Rule::requiredIf($email), 'nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:'.($short ? EventMessage::SHORT_MAX : EventMessage::MAX)],
            'last' => ['nullable', 'string', 'max:30'],
        ], [
            'by.required' => 'Please choose how it goes out.',
            'by.*.in' => 'One of the ways chosen is switched off now. Please reload the page.',
            'to.required' => 'Please choose who gets it.',
            'people.required' => 'Please choose at least one person.',
            'subject.required' => 'Please write a subject for the email.',
            'message.required' => 'Please write your message.',
            'message.max' => $short ? 'WhatsApp takes at most :max letters. Please shorten it, or send it only by email.' : 'Please write at most :max letters.',
        ]);

        $message = ['subject' => $email ? self::line($data['subject']) : '', 'message' => self::text($data['message']), 'channels' => array_values(array_unique($by))];
        // A test: the window stays as it is, to send it to the others then.
        if ($data['to'] === EventMessage::TO_ME) {
            $addresses = EventMessage::test($event, $message, $request->user());
            if (! $addresses) {
                return response()->json(['success' => false, 'message' => 'Your account has no email address or mobile number for the way chosen.'], 422);
            }
            static::logInfo('Test message sent', ['event' => $event->uid, 'channels' => $message['channels'], 'by' => $request->user()->id]);

            return response()->json(['success' => true, 'message' => 'The test is on its way to '.implode(' and ', $addresses).'.']);
        }

        $only = null;
        $left = 0;
        if ($data['to'] === EventMessage::TO_CHOSEN) {
            $uids = array_unique($data['people']);
            $only = EventMessage::chosen($event, $uids);
            $left = count($uids) - count($only);
            if ($only === []) {
                throw ValidationException::withMessages(['people' => 'The people chosen have cancelled. Please choose somebody who is registered.']);
            }
        }
        // By WhatsApp alone to people who gave no mobile, nobody would get it.
        $count = EventMessage::reached($event, $message['channels'], $only);
        if (! $count) {
            return response()->json(['success' => false, 'message' => 'Nothing was sent: none of them has '.implode(' or ', array_filter([$email ? 'an email address' : '', $short ? 'a mobile number' : ''])).' to send it to.'], 422);
        }
        $without = ($only === null ? EventReminder::count($event) : count($only)) - $count;
        if (! EventMessage::send($event, $message, $only, $data['last'] ?? null, (int) $request->user()->id)) {
            return response()->json(['success' => false, 'message' => 'Nothing was sent now: a message already went out after this page was opened. Reload the page, then send yours if it is still needed.'], 422);
        }
        static::logInfo('Message sent', ['event' => $event->uid, 'to' => $data['to'], 'channels' => $message['channels'], 'registrations' => $count, 'by' => $request->user()->id]);
        $says = 'Your message is on its way to '.$count.' '.Str::plural('person', $count).'.'.($without ? ' '.$without.' can\'t be reached this way.' : '').($left ? ' '.$left.' of those chosen cancelled meanwhile.' : '');

        return response()->json(['success' => true, 'message' => $says, 'redirect_url' => route('events.manage.attendees', $event->uid)]);
    }

    /** One line: no line breaks in a subject. */
    private static function line(mixed $value): string
    {
        return is_string($value) ? Str::squish($value) : '';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim(str_replace(["\r\n", "\r"], "\n", $value)) : '';
    }

    /** @return string[] */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /** Another organisation's event looks like a missing one. */
    private function event(Request $request, string $uid): Event
    {
        $event = Event::query()->with('organisation:id,uid,name')->where('uid', $uid)->firstOrFail();
        abort_unless(EventAccess::canManageEvent($request->user(), $event), 404);

        return $event;
    }
}
