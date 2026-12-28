<?php

namespace Iquesters\Event\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Iquesters\Event\Models\Event;
use Iquesters\Foundation\Services\Records\RecordAnswer;
use Iquesters\Foundation\Services\Records\RecordHistory;
use Iquesters\Foundation\Services\Records\RecordRules;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The link of the agenda screen for the hall: /agenda/{key}, opened without signing in. The long
 * key is the address, made the first time it is asked for.
 *
 * Saving the events table through the entity API (PUT entity/update/events/{uid}) lets only two
 * things through, by someone who manages the event: a new link, and the setting of Days and
 * sessions (ask people which days they come). The key is made here, never sent by the page; the
 * old link stops at once. The event itself is saved by its own form.
 */
final class AgendaLinkRules implements RecordRules
{
    use Loggable;

    /** What the page sends (form schema event-agenda-link): nothing else is read. */
    public const NEW_LINK = 'new_agenda_link';

    /** What Days and sessions sends (form schema event-schedule). */
    public const ASK_DAYS = 'ask_days';

    private bool $newLink = false;

    private bool $askedDays = false;

    /** The screen's address. */
    public static function url(Event $event): string
    {
        if (! $event->agenda_key) {
            // Asked for twice at the same moment: the first key made is the one both get.
            Event::query()->whereKey($event->id)->whereNull('agenda_key')->toBase()->update(['agenda_key' => Str::random(32)]);
            $event->setAttribute('agenda_key', Event::query()->whereKey($event->id)->value('agenda_key'))->syncOriginalAttribute('agenda_key');
        }

        return route('events.agenda.screen', $event->agenda_key);
    }

    public function allows(?Authenticatable $user, string $action, ?string $uid, array $input): bool
    {
        $this->newLink = filter_var($input[self::NEW_LINK] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($action !== 'update' || (! $this->newLink && ! array_key_exists(self::ASK_DAYS, $input))) {
            return false;
        }
        $event = Event::query()->where('uid', (string) $uid)->first();

        return $event && EventAccess::canManageEvent($user, $event) && EventFeatures::on($event, EventFeatures::SCHEDULE);
    }

    public function prepare(string $action, ?string $uid, array $input): array
    {
        if ($this->newLink) {
            return ['agenda_key' => Str::random(32)];
        }
        $this->askedDays = (bool) Event::query()->where('uid', $uid)->lockForUpdate()->value('ask_days');

        return ['ask_days' => filter_var($input[self::ASK_DAYS], FILTER_VALIDATE_BOOLEAN)];
    }

    /** That there is a new link, never the link itself: whoever has it sees the screen. */
    public function history(string $action, object $record, RecordHistory $history): void
    {
        if (! $this->newLink) {
            if ((bool) $record->ask_days !== $this->askedDays) {
                $history->say('event.event_changed', ['events', (string) $record->uid], EventActivity::changes(['ask_days' => [$this->askedDays, (bool) $record->ask_days]]), (int) $record->organisation_id);
            }
            self::logInfo('Agenda setting saved', ['event' => $record->uid, 'by' => auth()->id()]);

            return;
        }
        $history->say('event.event_changed', ['events', (string) $record->uid], ['also_changed' => ['agenda_key']], (int) $record->organisation_id);
        self::logInfo('Agenda screen: new link', ['event' => $record->uid, 'by' => auth()->id()]);
    }

    public function saved(string $action, object $record): mixed
    {
        return $this->newLink
            ? ['uid' => $record->uid, 'url' => route('events.agenda.screen', $record->agenda_key)]
            : new RecordAnswer(['uid' => $record->uid], $record->ask_days ? 'People will be asked which days they come.' : 'Saved.');
    }
}
