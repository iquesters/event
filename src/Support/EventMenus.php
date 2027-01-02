<?php

namespace Iquesters\Event\Support;

use Closure;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\EventSchedule;
use Iquesters\Event\Services\EventSeating;
use Iquesters\Foundation\Support\PublicSite;

/**
 * An event's other pages for its admins, in a few menus (an opened event in Manage events). A menu
 * shows only what the event has; one with nothing in it isn't there.
 */
final class EventMenus
{
    /** Each menu's own icon. */
    public const ICONS = ['Attendees' => 'users', 'Crew' => 'people-group', 'Agenda' => 'calendar-days', 'Feedback' => 'comment-dots', 'View' => 'eye'];

    /** @var array<string, array<string, Closure(Event): ?array{label: string, url: string, icon: string}>> */
    private static array $added = [];

    /**
     * Another module's own page in one of the menus, after the ones there (its provider says so when it starts).
     *
     * @param  string  $key  the entry's own name: added again, it takes the place of the one before
     * @param  Closure(Event): ?array{label: string, url: string, icon: string}  $entry  null: not for this event
     */
    public static function add(string $menu, string $key, Closure $entry): void
    {
        self::$added[$menu][$key] = $entry;
    }

    /** @return array<string, list<array{label: string, url: string, icon: string, copy?: string}>> "copy": copies the address and says so */
    public static function of(Event $event): array
    {
        $agenda = app(EventSchedule::class)->isOn($event);
        $published = $event->status !== Event::STATUS_DRAFT;
        $feedback = (bool) $event->feedback_enabled;
        $page = fn (string $name) => route('events.manage.'.$name, $event->uid);
        $crew = EventTables::crewUrl($event);

        $menus = [
            'Attendees' => [
                self::item('Attendees', $page('attendees'), 'users'),
                $event->is_paid ? self::item('Free passes and codes', $page('codes'), 'ticket') : null,
                app(EventSeating::class)->isOn($event) ? self::item('Seats', $page('seats'), 'chair') : null,
            ],
            'Crew' => [
                $crew ? self::item('Crew', $crew, 'people-group') : null,
                self::item('Crew page', route('events.crew.show', $event->uid), 'arrow-up-right-from-square'),
                self::item('Copy crew link', route('events.crew.show', $event->uid), 'copy') + ['copy' => 'Crew link copied'],
            ],
            'Agenda' => $agenda ? [
                self::item('Days and sessions', $page('schedule'), 'calendar-days'),
                self::item('Run the agenda', $page('agenda'), 'stopwatch'),
                $published ? self::item('Agenda screen', AgendaLinkRules::url($event), 'tv') : null,
            ] : [],
            'Feedback' => [
                $feedback && ($forms = EventTables::feedbackFormsUrl($event)) ? self::item('Feedback forms', $forms, 'comment-dots') : null,
                EventFeatures::on($event, EventFeatures::SCREENS) ? self::item('Screen and feedback wall', $page('screen'), 'display') : null,
            ],
            'View' => [
                $published ? self::item('Event page', PublicSite::route('events.show', $event->uid), 'eye') : null,
                $event->isPublic() ? self::item('Public page', PublicSite::route('events.public', $event->uid), 'globe') : null,
            ],
        ];
        foreach (self::$added as $menu => $entries) {
            array_push($menus[$menu], ...array_values(array_map(fn (Closure $entry) => $entry($event), $entries)));
        }

        return array_filter(array_map(fn (array $items) => array_values(array_filter($items)), $menus));
    }

    /** @return array{label: string, url: string, icon: string} */
    private static function item(string $label, string $url, string $icon): array
    {
        return ['label' => $label, 'url' => $url, 'icon' => $icon];
    }
}
