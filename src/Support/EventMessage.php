<?php

namespace Iquesters\Event\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;

/**
 * A message an organiser writes (Attendees page, Send message), to everyone registered or to some
 * of them, by the channels they choose; first as a test to themselves, if they like. What it says about the event (name, date, place, link) is
 * always in it: part of the message event.message, which organisations can't change.
 */
final class EventMessage
{
    public const MESSAGE = 'event.message';

    public const TO_EVERYONE = 'everyone';

    public const TO_CHOSEN = 'chosen';

    /** A test, to the organiser alone. */
    public const TO_ME = 'me';

    public const EMAIL = 'email';

    /** How long the organiser's text can be; the channels with one line (WhatsApp) take less. */
    public const MAX = 5000;

    public const SHORT_MAX = 600;

    private const PREVIEW = 'Iquesters\Notifications\Support\Preview';

    /** Whether there is somebody to write to: published (also once it has started or is over), and people registered here. */
    public static function possible(Event $event): bool
    {
        return $event->status === Event::STATUS_PUBLISHED && EventReminder::count($event) > 0;
    }

    /** @return array<int, array<string, mixed>> the form's choices of channels; one that is off says why */
    public static function channels(Event $event): array
    {
        return array_map(
            fn (array $channel) => ['value' => $channel['key'], 'label' => $channel['label']] + ($channel['off'] === null ? [] : ['disabled' => true, 'hint' => $channel['off']]),
            MessageChannels::of(self::MESSAGE, (int) $event->organisation_id),
        );
    }

    /** @return string[] the keys of those it can go by now */
    public static function open(Event $event): array
    {
        return array_column(array_filter(self::channels($event), fn (array $channel) => ! isset($channel['disabled'])), 'value');
    }

    /** @return array<int, array{value: string, label: string, hint: string}> the form's list of people, by name: one for each registration */
    public static function people(Event $event): array
    {
        $people = [];
        foreach (EventNotifications::everyone($event) as $person) {
            $people[] = ['value' => $person['registration']->uid, 'label' => (string) $person['name'], 'hint' => implode(' · ', array_filter([$person['email'], $person['phone']]))];
        }
        usort($people, fn (array $a, array $b) => strnatcasecmp($a['label'], $b['label']));

        return $people;
    }

    /**
     * The registrations chosen that can get it: of this event, not cancelled.
     *
     * @param  string[]  $uids
     * @return int[]
     */
    public static function chosen(Event $event, array $uids): array
    {
        return self::registrations($event)->whereIn('uid', $uids)->pluck('id')->all();
    }

    /**
     * What the window shows while it is written: how many it goes to, and the message as the first
     * of them gets it. Nothing is sent or saved.
     *
     * @param  string[]  $by  channels
     * @param  int[]|null  $only  these registrations; null: everyone
     * @param  Model|null  $organiser  a test, to them alone
     * @return array{test: bool, people: int, email: int, phone: int, name: ?string, shown: array<string, array<string, string>>}
     */
    public static function preview(Event $event, string $subject, string $message, array $by, ?array $only, ?Model $organiser = null): array
    {
        $shown = [];
        $person = $message !== '' && $by && class_exists(self::PREVIEW) ? EventNotifications::everyone($event, ids: $only)->current() : null;
        if ($person) {
            $person = ($organiser ? self::organiser($organiser) : []) + $person;
            $values = Messages::get(self::MESSAGE)['values']($event, ['subject' => $subject, 'message' => $message], $person);
            $shown = array_intersect_key((self::PREVIEW)::of(self::MESSAGE, (int) $event->organisation_id, $values, $person['name']), array_flip($by));
        }

        return [
            'test' => $organiser !== null,
            'people' => self::to($event, $only)->count(),
            'email' => self::reached($event, [self::EMAIL], $only),
            'phone' => self::reached($event, ['phone'], $only),
            'name' => $person['name'] ?? null,
            'shown' => $shown,
        ];
    }

    /**
     * How many have an address for at least one of the channels: email by email, all others by the
     * mobile given at registration, as EventNotifications::everyone() hands them over.
     *
     * @param  string[]  $by
     * @param  int[]|null  $only  these registrations; null: everyone
     */
    public static function reached(Event $event, array $by, ?array $only): int
    {
        return self::to($event, $only)->where(function ($q) use ($by) {
            if (in_array(self::EMAIL, $by, true)) {
                $q->where('email', '<>', '')->orWhereHas('user', fn ($user) => $user->where('email', '<>', ''));
            }
            if (array_diff($by, [self::EMAIL]) !== []) {
                $q->orWhere('phone', '<>', '');
            }
        })->count();
    }

    /**
     * Send it. Two clicks, or two organisers at once: only the first one sends, the other still
     * has the time of the message before it.
     *
     * @param  array{subject: string, message: string, channels: string[]}  $message
     * @param  int[]|null  $only  the registrations it goes to (chosen()); null: everyone
     * @param  string|null  $last  when the last one went, as the page showed it (last())
     */
    public static function send(Event $event, array $message, ?array $only, ?string $last, int $by): bool
    {
        return DB::transaction(function () use ($event, $message, $only, $last, $by) {
            Event::query()->whereKey($event->getKey())->lockForUpdate()->first();
            if ((string) self::last($event) !== (string) $last) {
                return false;
            }
            $event->setMeta(Event::META_MESSAGED_AT, now()->toDateTimeString(), $by);
            // Never its text.
            ActivityLog::record('event.message_sent', $event, [
                'registrations' => self::reached($event, $message['channels'], $only),
                'channels' => implode(', ', $message['channels']),
            ], (int) $event->organisation_id);
            Hook::fire(self::MESSAGE, $event, $message + ['registrations' => $only]);

            return true;
        });
    }

    /**
     * Send it to the organiser alone, the same way as to the others: with the event as the first
     * person registered gets it, under the organiser's own name. It isn't noted as a message sent.
     *
     * @param  array{subject: string, message: string, channels: string[]}  $message
     * @return string[] the addresses it goes to; none: the account has none for the channels chosen
     */
    public static function test(Event $event, array $message, Model $organiser): array
    {
        $me = self::organiser($organiser);
        // Email by email, all others to the mobile.
        $message['channels'] = array_values(array_filter($message['channels'], fn (string $channel) => filled($me[$channel === self::EMAIL ? 'email' : 'phone'])));
        $addresses = array_values(array_unique(array_map(fn (string $channel) => $me[$channel === self::EMAIL ? 'email' : 'phone'], $message['channels'])));
        if ($addresses) {
            $message['subject'] = $message['subject'] === '' ? '' : '[Test] '.$message['subject'];
            Hook::fire(self::MESSAGE, $event, $message + ['registrations' => null, 'test' => $me]);
        }

        return $addresses;
    }

    /** @return array{name: string, email: ?string, phone: ?string, user_id: int} */
    private static function organiser(Model $user): array
    {
        return ['name' => (string) $user->name, 'email' => $user->email, 'phone' => $user->phone, 'user_id' => (int) $user->getKey()];
    }

    /** When the last one went (UTC); null: none yet. */
    public static function last(Event $event): ?string
    {
        return $event->metas()->where('meta_key', Event::META_MESSAGED_AT)->value('meta_value');
    }

    /** @param int[]|null $only these registrations; null: everyone */
    private static function to(Event $event, ?array $only): HasMany
    {
        return self::registrations($event)->when($only !== null, fn ($q) => $q->whereKey($only));
    }

    /** Everyone with a place at the event, as EventNotifications::everyone(). */
    private static function registrations(Event $event): HasMany
    {
        return $event->registrations()->whereIn('status', EventRegistration::ACTIVE_STATUSES);
    }
}
