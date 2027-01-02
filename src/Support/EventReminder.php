<?php

namespace Iquesters\Event\Support;

use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventRegistration;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Hook;

/**
 * The reminder an organiser sends with a button (Attendees page): the message event.reminder, to
 * everyone registered. Console\SendReminders sends the same one by itself (setting reminder_hours).
 */
final class EventReminder
{
    public const MESSAGE = 'event.reminder';

    /** Of iquesters/notifications, by name: this module works without it. */
    private const CHANNELS = 'Iquesters\Notifications\Support\Channels';

    private const RULES = 'Iquesters\Notifications\Support\SendingRules';

    private const TYPES = 'Iquesters\Notifications\Support\NotificationTypes';

    /** Whether there is somebody to remind: published, not started yet, and people registered here. */
    public static function possible(Event $event): bool
    {
        return $event->status === Event::STATUS_PUBLISHED && $event->starts_at?->isFuture() && self::count($event) > 0;
    }

    /** How many registrations get it (each once: who registered, not their guests). */
    public static function count(Event $event): int
    {
        return $event->registrations()->whereIn('status', EventRegistration::ACTIVE_STATUSES)->count();
    }

    /** Messages to everyone go out only with the platform's queue (notifications, setting use_queue): without it no organisation can switch this one on. */
    public static function waitsForQueue(): bool
    {
        return ($type = self::type()) !== null && (self::RULES)::waitsForQueue($type);
    }

    /** @return string[] how it goes out now, e.g. ["Email", "WhatsApp"]; empty: it is switched off, or waitsForQueue() */
    public static function channels(Event $event): array
    {
        $type = self::type();
        if ($type === null || self::waitsForQueue()) {
            return [];
        }
        $labels = [];
        foreach ((self::CHANNELS)::all() as $key => $channel) {
            if ((self::CHANNELS)::carries($channel, $type) && (self::RULES)::off(self::MESSAGE, $key, (int) $event->organisation_id) === null) {
                $labels[] = $channel->label();
            }
        }

        return $labels;
    }

    /** The message, as iquesters/notifications knows it; null without that module. */
    private static function type(): ?array
    {
        return class_exists(self::CHANNELS) && class_exists(self::RULES) && class_exists(self::TYPES) ? app(self::TYPES)->get(self::MESSAGE) : null;
    }

    /**
     * Send it. Two clicks, or two organisers at once: only the first one sends, the other still
     * has the time of the reminder before it.
     *
     * @param  string|null  $last  when the last one went, as the page showed it (reminded_at)
     */
    public static function send(Event $event, ?string $last, int $by): bool
    {
        return DB::transaction(function () use ($event, $last, $by) {
            Event::query()->whereKey($event->getKey())->lockForUpdate()->first();
            if ((string) self::last($event) !== (string) $last) {
                return false;
            }
            $event->setMeta(Event::META_REMINDED_AT, now()->toDateTimeString(), $by);
            ActivityLog::record('event.reminder_sent', $event, ['registrations' => self::count($event)], (int) $event->organisation_id);
            Hook::fire(self::MESSAGE, $event);

            return true;
        });
    }

    /** When the last reminder went (UTC); null: none yet. */
    public static function last(Event $event): ?string
    {
        return $event->metas()->where('meta_key', Event::META_REMINDED_AT)->value('meta_value');
    }
}
