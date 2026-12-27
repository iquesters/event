<?php

namespace Iquesters\Event\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Counts, for an event booked on another website, who opens its page and who is sent on to
 * the booking site. Nothing is kept in the browser and no IP address is saved: a visitor is
 * a code made from their address and browser with a key that lasts one day and is then gone,
 * so the same person's visits that day count as one and nobody can work out who it was.
 *
 * Bots and link previews aren't counted, nor the same visitor again within a few seconds.
 * Counting never stops anyone: when it fails, that is logged and they go on.
 */
class BookingVisits
{
    use Loggable;

    /** The same visitor again within this time counts once. */
    private const REPEAT_SECONDS = 5;

    /** "cubot" is a make of phone. */
    private const BOTS = '/(?<!cu)bot\b|(?<!cu)bot[\/_-]|crawl|spider|slurp|preview|externalhit|facebookcatalog|whatsapp|embedly|pagerenderer|lighthouse|headless|curl|wget|python|go-http|java\/|axios|node-fetch|monitor/i';

    /** A click or a page opened in this app. */
    public function fromRequest(Event $event, string $kind, string $place, Request $request): bool
    {
        // A browser that only looks ahead, or asks for the headers, hasn't clicked.
        if ($request->isMethod('HEAD') || str_contains(strtolower($request->header('Sec-Purpose', '').$request->header('Purpose', '')), 'prefetch')) {
            return false;
        }

        return $this->record($event, $kind, $place, (string) $request->userAgent(), self::who((string) $request->ip(), (string) $request->userAgent()));
    }

    /** @param  string  $who  who() of the visitor; another site of ours works it out the same way */
    public function record(Event $event, string $kind, string $place, string $agent, string $who): bool
    {
        try {
            if (! $event->isBookedElsewhere() || trim($agent) === '' || preg_match(self::BOTS, $agent)) {
                return false;
            }
            $visitor = substr(hash_hmac('sha256', $event->uid.'|'.$who, $this->keyOfToday()), 0, 32);
            $again = EventBookingVisit::query()->where('event_id', $event->id)->where('visitor', $visitor)->where('kind', $kind)
                ->where('visited_at', '>', now()->subSeconds(self::REPEAT_SECONDS))->exists();
            if ($again) {
                return false;
            }
            EventBookingVisit::create([
                'event_id' => $event->id,
                'organisation_id' => $event->organisation_id,
                'kind' => $kind,
                'place' => in_array($place, EventBookingVisit::PLACES, true) ? $place : EventBookingVisit::PLACES[0],
                'device' => preg_match('/mobi|android|iphone|ipad|ipod/i', $agent) ? 'phone' : 'computer',
                'booking_host' => (string) $event->bookingHost(),
                'visitor' => $visitor,
                'visited_at' => now(),
            ]);

            return true;
        } catch (\Throwable $e) {
            static::logWarning('A visit to an event booked elsewhere was not counted', ['event' => $event->uid, 'kind' => $kind, 'error' => $e::class]);

            return false;
        }
    }

    public static function who(string $ip, string $agent): string
    {
        return hash('sha256', $ip.'|'.$agent);
    }

    /** Random, for one day of the app's own time zone, then gone. */
    private function keyOfToday(): string
    {
        $now = now()->setTimezone(LocalTime::typedZone());
        $name = 'event:booking-visits:'.$now->toDateString();
        Cache::add($name, Str::random(64), $now->copy()->endOfDay());

        return (string) Cache::get($name);
    }
}
