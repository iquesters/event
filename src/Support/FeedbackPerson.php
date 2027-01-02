<?php

namespace Iquesters\Event\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\UserModel;

/**
 * Who gave a feedback, as far as we know. Someone signed in is known. Else an email and a mobile
 * were typed, and anyone can type somebody else's: the name of an account is said to the visitor
 * only when both are that account's, and to the organiser also when that person is registered
 * for the event (so they know them already).
 */
final class FeedbackPerson
{
    public const ANONYMOUS = 'Anonymous';

    private function __construct(
        /** @var array<int, true> */
        private readonly array $users,
        /** @var array<string, true> */
        private readonly array $emails,
        /** @var array<string, true> */
        private readonly array $phones,
    ) {}

    /** For an event's organiser: who is registered for it. */
    public static function at(Event $event): self
    {
        $registered = DB::table('event_registrations')->where('event_id', $event->id)->where('status', EventRegistration::STATUS_REGISTERED);
        $rows = (clone $registered)->get(['user_id', 'email', 'phone']);
        if (Schema::hasTable('event_registration_people')) {
            $rows = $rows->concat(DB::table('event_registration_people')->whereIn('registration_id', (clone $registered)->select('id'))->get(['email', 'phone']));
        }

        return new self(
            $rows->pluck('user_id')->filter()->mapWithKeys(fn ($id) => [(int) $id => true])->all(),
            $rows->pluck('email')->filter()->mapWithKeys(fn ($email) => [mb_strtolower(trim($email)) => true])->all(),
            $rows->pluck('phone')->filter()->mapWithKeys(fn ($phone) => [self::digits($phone) => true])->all(),
        );
    }

    public function isRegistered(EventFeedbackResponse $response): bool
    {
        return isset($this->users[(int) $response->user_id])
            || isset($this->users[(int) $response->matched_user_id])
            || ($response->email !== null && isset($this->emails[$response->email]))
            || ($response->phone !== null && isset($this->phones[self::digits($response->phone)]));
    }

    /** For the organiser: the person's name, else the email or mobile typed. */
    public function name(EventFeedbackResponse $response): string
    {
        return match (true) {
            $response->anonymous => self::ANONYMOUS,
            self::known($response) !== null => self::known($response),
            $response->matchedUser !== null && isset($this->users[(int) $response->matched_user_id]) => (string) $response->matchedUser->name,
            default => $response->email ?? $response->phone ?? '—',
        };
    }

    /** What may be said to anyone: to the visitor, and on the event's screen. Null: no name. */
    public static function known(EventFeedbackResponse $response): ?string
    {
        $name = match (true) {
            $response->user_id !== null => $response->user?->name,
            self::isOneAccount($response) => $response->matchedUser->name,
            default => $response->getMeta(EventFeedbackResponse::NAME),
        };

        return filled($name) ? (string) $name : null;
    }

    /** The picture of the account known() names, if it has one. */
    public static function picture(EventFeedbackResponse $response): ?string
    {
        $account = match (true) {
            $response->user_id !== null => $response->user,
            self::isOneAccount($response) => $response->matchedUser,
            default => null,
        };

        return $account && method_exists($account, 'pictureUrl') ? $account->pictureUrl() : null;
    }

    /** Are the email and the mobile typed both the same account's? */
    public static function isOneAccount(EventFeedbackResponse $response): bool
    {
        $account = $response->matched_user_id ? $response->matchedUser : null;

        return $account !== null && $response->email !== null && $response->phone !== null
            && mb_strtolower(trim((string) $account->email)) === $response->email
            && self::digits((string) $account->phone) === self::digits($response->phone);
    }

    /**
     * The account with this email or mobile. They are of two people: the one registered for the
     * event, else the one of the email.
     */
    public static function account(Event $event, string $email, string $phone): ?Model
    {
        $accounts = UserModel::query()->where('email', $email)
            ->orWhereIn('phone', self::spellings($phone))
            ->limit(5)->get();
        if ($accounts->count() > 1) {
            $registered = EventRegistration::query()->where('event_id', $event->id)->where('status', EventRegistration::STATUS_REGISTERED)
                ->whereIn('user_id', $accounts->modelKeys())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $accounts = $accounts->sortByDesc(fn ($a) => [in_array((int) $a->getKey(), $registered, true), mb_strtolower((string) $a->email) === $email]);
        }

        return $accounts->first();
    }

    /** @return string[] how this number may be stored */
    public static function spellings(string $phone): array
    {
        $digits = self::digits($phone);

        return array_values(array_unique(array_filter([$phone, Phone::format(...Phone::split($phone)), '+'.$digits, $digits])));
    }

    /** "+91 98000 00001" and "+919800000001" are the same number; one without a country code is read as the site's own. */
    private static function digits(?string $phone): string
    {
        [$code, $number] = Phone::split($phone);

        return preg_replace('/\D/', '', Phone::format($code, $number) ?? (string) $phone);
    }
}
