<?php

namespace Iquesters\Event\Console;

use Illuminate\Console\Command;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Hook;

/**
 * Every five minutes (scheduled by the module): each published event that starts within the
 * next hours (event setting reminder_hours; 0: none) fires event.reminder, once. Not one an
 * organiser has sent already (Support\EventReminder).
 *
 *     php artisan event:send-reminders
 */
class SendReminders extends Command
{
    protected $signature = 'event:send-reminders';

    protected $description = 'Remind the people of events that start soon';

    public function handle(): int
    {
        $hours = (int) ConfProvider::from(Module::EVENT)->reminder_hours;
        if ($hours < 1) {
            return self::SUCCESS;
        }
        $soon = now()->addHours($hours);
        $events = Event::query()
            ->where('status', Event::STATUS_PUBLISHED)
            ->whereBetween('starts_at', [now(), $soon])
            ->whereDoesntHave('metas', fn ($q) => $q->where('meta_key', Event::META_REMINDED_AT))
            ->get();

        foreach ($events as $event) {
            // Noted first: never a second time.
            $event->setMeta(Event::META_REMINDED_AT, now()->toDateTimeString(), Author::SYSTEM);
            Hook::fire('event.reminder', $event);
        }

        return self::SUCCESS;
    }
}
