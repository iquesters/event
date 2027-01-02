<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventAgendaSessionReservation;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Event\Models\EventCrewDuty;
use Iquesters\Event\Models\EventCrewMember;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventFeedbackResponseMeta;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Event\Models\EventRegistrationEdit;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * This module's part when someone deletes their account or merges two (foundation
 * AccountLifecycle, run by user-management):
 *   - blocker: a registration for an event not over yet that is paid, waiting for payment
 *     or whose payment is being checked ("finish or cancel it first");
 *   - eraser:  their registrations stay as "Deleted user" (no email, mobile, note or
 *     history; their guests' names blanked, counts and tickets kept); one for an event
 *     still to come is cancelled, so the organiser's numbers are right; their feedback
 *     becomes anonymous; they are in no crew any more;
 *   - mover:   registrations and feedback move to the kept account. Both registered for
 *     the same event: both are kept and marked for the organiser as one person. So do their
 *     places in a crew; both in the same one: one place with the duties of both.
 */
final class AccountData
{
    use Loggable;

    public const DELETED_NAME = 'Deleted user';

    public static function register(): void
    {
        if (! class_exists(AccountLifecycle::class)) {
            return;
        }
        AccountLifecycle::blocker('event', fn (int $userId) => self::blockers($userId));
        AccountLifecycle::eraser('event', fn (int $userId) => self::erase($userId));
        AccountLifecycle::mover('event', fn (int $from, int $to) => self::move($from, $to));
    }

    /** @return array<int, string> */
    public static function blockers(int $userId): array
    {
        $messages = [];
        // A cancelled event's registration can't be paid, changed or cancelled any more: never in the way.
        $live = self::upcoming($userId)
            ->where('status', '!=', EventRegistration::STATUS_CANCELLED)
            ->whereHas('event', fn ($q) => $q->where('status', '!=', Event::STATUS_CANCELLED));
        foreach ($live->with('event')->get() as $registration) {
            $event = $registration->event;
            $what = '"'.$event->title.'" on '.LocalTime::show($event->starts_at, 'date');
            $message = match ($registration->status) {
                EventRegistration::STATUS_AWAITING_PAYMENT => "Your registration for {$what} is waiting for payment. Pay for it or cancel it first.",
                EventRegistration::STATUS_UNDER_REVIEW => "Your payment for {$what} is being checked. Try again once it is.",
                default => self::isPaid($registration) ? "Your paid registration for {$what}. Cancel it first, or wait until the event is over." : null,
            };
            if ($message) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    public static function erase(int $userId): void
    {
        // Still to come: cancelled (the person is gone), so the organiser's numbers are right.
        $upcoming = self::upcoming($userId)->where('status', '!=', EventRegistration::STATUS_CANCELLED);
        $going = (clone $upcoming)->with('event:id,organisation_id')->get(['id', 'event_id']);
        $ids = $going->pluck('id')->all();
        // As a registration cancelled one by one: its seats and its places at sessions are free again
        // (the update below is one query, so the model's own cancel hook doesn't run).
        \Iquesters\Event\Services\EventSeating::releaseAll($ids);
        if ($ids !== [] && Schema::hasTable('event_agenda_session_reservations')) {
            EventAgendaSessionReservation::query()->whereIn('registration_id', $ids)->delete();
        }
        $upcoming->update(['status' => EventRegistration::STATUS_CANCELLED]);
        // One entry for each organisation, with how many.
        foreach ($going->groupBy(fn (EventRegistration $r) => (int) $r->event->organisation_id) as $organisationId => $registrations) {
            ActivityLog::record('event.registration_cancelled', null, ['registrations' => $registrations->count(), 'cancelled_by' => EventActivity::BY_DELETION], (int) $organisationId);
        }
        if ($ids !== []) {
            static::logInfo('Registrations of a deleted account cancelled', ['user_id' => $userId, 'registrations' => count($ids)]);
        }

        foreach (EventRegistration::query()->where('user_id', $userId)->get() as $registration) {
            $people = array_map(function (array $person) {
                $registrant = ($person['role'] ?? null) === 'registrant';

                return array_merge($person, [
                    'name' => $registrant ? self::DELETED_NAME : 'Guest',
                    'email' => null,
                    'phone' => null,
                    'member_details' => [],
                    'member_input' => [],
                ]);
            }, $registration->peopleList());

            $registration->forceFill([
                'name' => self::DELETED_NAME,
                'email' => null,
                'phone' => null,
                'note' => null,
            ])->saveQuietly();
            // Its people without what identifies them, and no history of changes (it names people).
            if ($people !== []) {
                $registration->savePeople($people);
            }
            $registration->edits()->delete();
            if (in_array($registration->id, $ids, true)) {
                Hook::fire('event.registration.cancelled', $registration, ['by' => 'deletion']);
            }
        }

        // Their feedback stays without what identifies them, also what was typed without signing in
        // (their email or mobile may stand in one that was never matched to an account).
        $account = UserModel::query()->find($userId);
        $email = mb_strtolower(trim((string) $account?->email));
        $phones = filled($account?->phone) ? FeedbackPerson::spellings((string) $account->phone) : [];
        $feedback = EventFeedbackResponse::query()->where(fn ($q) => $q->where('user_id', $userId)->orWhere('matched_user_id', $userId)
            ->orWhere(fn ($q) => $q->whereNull('user_id')->whereNull('matched_user_id')
                ->where(fn ($q) => $q->where('email', $email)->orWhereIn('phone', $phones))));
        EventFeedbackResponseMeta::query()->whereIn('ref_parent', (clone $feedback)->select('id'))->delete();
        $feedback->update(['anonymous' => true, 'email' => null, 'phone' => null, 'matched_user_id' => null]);
        // Of another account's (a family's mobile) only that email or mobile goes: the rest is theirs.
        EventFeedbackResponse::query()->where('email', $email)->update(['email' => null]);
        EventFeedbackResponse::query()->whereIn('phone', $phones)->update(['phone' => null]);
        // With their duties; who checked someone in or gave food stays as a number.
        EventCrewMember::query()->where('user_id', $userId)->delete();
    }

    /** @return array<int, string> */
    public static function move(int $from, int $to): array
    {
        $notes = [];
        $keptEvents = EventRegistration::query()->where('user_id', $to)->pluck('id', 'event_id');
        $when = now()->toDateString();

        foreach (EventRegistration::query()->where('user_id', $from)->with('event')->get() as $registration) {
            $keptId = $keptEvents[$registration->event_id] ?? null;
            if (! $keptId) {
                $registration->forceFill(['user_id' => $to])->saveQuietly();

                continue;
            }
            $kept = EventRegistration::query()->find($keptId);
            // The kept account's was cancelled and this one is live: the live one is theirs now
            // (the cancelled one goes to the merged account; one person per event is unique).
            if (! $kept->isActive() && $registration->isActive()) {
                $registration->forceFill(['user_id' => null])->saveQuietly();
                $kept->forceFill(['user_id' => $from, 'note' => self::withNote($kept->note, "Cancelled; same person as registration {$registration->uid} (accounts merged {$when}).")])->saveQuietly();
                $registration->forceFill(['user_id' => $to, 'note' => self::withNote($registration->note, "Same person as cancelled registration {$kept->uid} (accounts merged {$when}).")])->saveQuietly();
                static::logInfo('Merged accounts: the live registration moved, the cancelled one stays behind', ['event_id' => $registration->event_id, 'moved' => $registration->id, 'cancelled' => $kept->id]);

                continue;
            }
            // One person per event (unique): this one stays with the merged account, both marked.
            $registration->forceFill(['note' => self::withNote($registration->note, "Same person as registration {$kept->uid} (accounts merged {$when}).")])->saveQuietly();
            $kept->forceFill(['note' => self::withNote($kept->note, "Same person as registration {$registration->uid} (accounts merged {$when}).")])->saveQuietly();
            $title = $registration->event?->title ?? 'an event';
            $notes[] = "Both accounts were registered for \"{$title}\": both registrations are kept, and the organiser can see they are the same person.";
            static::logInfo('Merged accounts were both registered for an event', ['event_id' => $registration->event_id, 'kept' => $kept->id, 'other' => $registration->id]);
        }
        EventRegistration::query()->where('added_by', $from)->update(['added_by' => $to]);
        EventRegistrationEdit::query()->where('user_id', $from)->update(['user_id' => $to]);
        EventBookingVisit::query()->where('user_id', $from)->update(['user_id' => $to]);

        EventFeedbackResponse::query()->where('user_id', $from)->update(['user_id' => $to]);
        EventFeedbackResponse::query()->where('matched_user_id', $from)->update(['matched_user_id' => $to]);

        self::moveCrew($from, $to);

        return $notes;
    }

    private static function moveCrew(int $from, int $to): void
    {
        $kept = EventCrewMember::query()->with('duties')->where('user_id', $to)->get()->keyBy('event_id');
        foreach (EventCrewMember::query()->with('duties')->where('user_id', $from)->get() as $member) {
            $same = $kept->get($member->event_id);
            if (! $same) {
                $member->forceFill(['user_id' => $to])->saveQuietly();

                continue;
            }
            $member->duties->whereNotIn('duty', $same->duties->pluck('duty')->all())
                ->each(fn (EventCrewDuty $duty) => $duty->forceFill(['crew_member_id' => $same->id])->saveQuietly());
            $member->delete();
        }
    }

    /** Their registrations for events not over yet. */
    private static function upcoming(int $userId)
    {
        $now = now();

        return EventRegistration::query()
            ->where('user_id', $userId)
            ->whereHas('event', fn ($q) => $q->where(fn ($w) => $w
                ->where('ends_at', '>=', $now)
                ->orWhere(fn ($x) => $x->whereNull('ends_at')->where('starts_at', '>=', $now->copy()->startOfDay()))));
    }

    /** Paid for: its order has something to pay (a free ticket's order does not count). */
    private static function isPaid(EventRegistration $registration): bool
    {
        if (! $registration->order_id) {
            return false;
        }
        $order = class_exists(\Iquesters\Commerce\Models\Order::class)
            ? \Iquesters\Commerce\Models\Order::query()->find($registration->order_id)
            : null;

        return $order ? (float) $order->total > 0 : true;
    }

    private static function withNote(?string $note, string $add): string
    {
        $note = trim((string) $note);

        return mb_substr($note === '' ? $add : $note.' '.$add, 0, 500);
    }
}
