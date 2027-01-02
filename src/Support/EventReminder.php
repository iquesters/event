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

    /** See MessageChannels::waitForQueue(). */
    public static function waitsForQueue(): bool
    {
        return MessageChannels::waitForQueue(self::MESSAGE);
    }

    /** @return string[] how it goes out now, e.g. ["Email", "WhatsApp"]; empty: it is switched off, or waitsForQueue() */
    public static function channels(Event $event): array
    {
        $on = array_filter(MessageChannels::of(self::MESSAGE, (int) $event->organisation_id), fn (array $channel) => $channel['off'] === null);

        return array_column($on, 'label');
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
