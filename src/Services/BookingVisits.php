<?php

namespace Iquesters\Event\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventBookingVisit;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * Counts, for an event booked on another website, who opens its page and who is sent on to
 * the booking site. Nothing is kept in the browser. A visitor is a code made from their
 * address and browser with a key that lasts one day and is then gone, so the same person's
 * visits that day count as one.
 *
 * For safety and security, who pressed the button is kept with it: the account of someone
 * signed in, else the IP address and browser. A page view keeps neither.
 *
 * Bots and link previews aren't counted, nor the same visitor again within a few seconds, nor more
 * page views of one event from one address in an hour than the setting booking_views_per_hour.
 * Counting never stops anyone: when it fails, that is logged and they go on.
 */
class BookingVisits
{
    use Loggable;

    /** The same visitor again within this time counts once. */
    private const REPEAT_SECONDS = 5;

    /** "cubot" is a make of phone. */
    private const BOTS = '/(?<!cu)bot\b|(?<!cu)bot[\/_-]|crawl|spider|slurp|preview|externalhit|facebookcatalog|whatsapp|embedly|pagerenderer|lighthouse|headless|curl|wget|python|go-http|java\/|axios|node-fetch|monitor/i';

    /** A click or a page opened in this app. $userId: who it is, when signed in. */
    public function fromRequest(Event $event, string $kind, string $place, Request $request, ?int $userId = null): bool
    {
        // A browser that only looks ahead, or asks for the headers, hasn't clicked.
        if ($request->isMethod('HEAD') || str_contains(strtolower($request->header('Sec-Purpose', '').$request->header('Purpose', '')), 'prefetch')) {
            return false;
        }

        $agent = (string) $request->userAgent();
        $person = match (true) {
            $kind !== EventBookingVisit::FORWARD => [],
            $userId !== null => ['user_id' => $userId],
            default => ['ip_address' => $request->ip(), 'user_agent' => mb_substr($agent, 0, 1000)],
        };

        return $this->record($event, $kind, $place, $agent, (string) $request->ip(), $person);
    }

    /**
     * @param  string  $ip  the visitor's address: only a code made from it is kept, unless $person has it
     * @param  array{user_id?: int, ip_address?: ?string, user_agent?: string}  $person
     */
    public function record(Event $event, string $kind, string $place, string $agent, string $ip, array $person = []): bool
    {
        try {
            if (! $event->isBookedElsewhere() || trim($agent) === '' || preg_match(self::BOTS, $agent)) {
                return false;
            }
            $visitor = substr(hash_hmac('sha256', $event->uid.'|'.$ip.'|'.$agent, $this->keyOfToday()), 0, 32);
            $again = EventBookingVisit::query()->where('event_id', $event->id)->where('visitor', $visitor)->where('kind', $kind)
                ->where('visited_at', '>', now()->subSeconds(self::REPEAT_SECONDS))->exists();
            if ($again || ($kind === EventBookingVisit::VIEW && ! $this->withinTheHour($event, $ip))) {
                return false;
            }
            EventBookingVisit::create($person + [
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

    /** Wherever the page was opened (here, our website, the app): one limit for all of them. */
    private function withinTheHour(Event $event, string $ip): bool
    {
        return (bool) RateLimiter::attempt('event-booking-views:'.$event->id.'|'.hash('sha256', $ip), (int) ConfProvider::from(Module::EVENT)->booking_views_per_hour, fn () => true, 3600);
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
