<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Services\EventSeating;

/**
 * How many of an event's tickets are left, in the words people see on its page: nothing while
 * there are plenty, "Filling fast", "Only 3 left", "Sold out". The share left decides, not a
 * fixed number, so an event of 20 and one of 1000 both read right (level()).
 *
 * A ticket has no more left than its own limit, the event's places and, with seating, the free
 * seats it is for. In person and online: places and seats limit only a ticket for in person.
 */
final class PassesLeft
{
    public const AVAILABLE = 'available';

    public const FILLING_FAST = 'filling_fast';

    public const LOW = 'low';

    public const SOLD_OUT = 'sold_out';

    /** "Filling fast": this share or less is left. */
    private const FILLING_SHARE = 0.3;

    /** "Only N left": the last share, at least and at most so many. */
    private const LOW_SHARE = 0.1;

    private const LOW_LEAST = 3;

    private const LOW_MOST = 50;

    /** No limit, or its total not known: available. "Only N left" never before half are sold. */
    public static function level(?int $left, ?int $total): string
    {
        if ($left === null) {
            return self::AVAILABLE;
        }
        if ($left <= 0) {
            return self::SOLD_OUT;
        }
        $total = max(0, (int) $total);
        $low = min(self::LOW_MOST, max(self::LOW_LEAST, (int) floor($total * self::LOW_SHARE)), intdiv($total, 2));

        return match (true) {
            $left <= $low => self::LOW,
            $left <= $total * self::FILLING_SHARE => self::FILLING_FAST,
            default => self::AVAILABLE,
        };
    }

    /**
     * The event's tickets on sale (by product id) and the event as a whole. Sold out as a whole:
     * no ticket left for a grown-up (who registers is one). sold_out: that is why nobody can
     * register now (not when it is cancelled, over or closed). Seats the viewer keeps while
     * registering are free to them.
     *
     * @return array{availability: string, label: string, note: ?string, sold_out: bool, tickets: array<int, array{availability: string, label: ?string}>}
     */
    public static function of(Event $event, ?int $viewerId = null): array
    {
        $seating = app(EventSeating::class);
        $seats = $seating->isOn($event) ? $seating->seatsLeftFor($event, $viewerId) : [];
        $places = $event->capacity === null ? null : [(int) $event->seatsLeft(), (int) $event->capacity];
        $hybrid = $event->isHybrid();

        $tickets = $stock = $grownUps = [];
        foreach ($event->is_paid ? EventProducts::tickets($event) : [] as $ticket) {
            $product = $ticket['product'];
            if ($ticket['bundle'] || ! $product->isOnSale()) {
                continue;
            }
            $own = $product->track_stock ? [(int) $product->stockLeft(), (int) $product->stock_quantity] : null;
            $limits = [$own];
            if (! $hybrid || ($ticket['attend'] ?? 'both') === 'in_person') {
                array_push($limits, $places, $seats[trim((string) ($ticket['zone'] ?? ''))] ?? null);
            }
            [$left, $total] = self::tightest($limits);
            $level = self::level($left, $total);
            $tickets[(int) $product->id] = ['availability' => $level, 'label' => self::label($level, $left)];
            if (($ticket['for'] ?? 'everyone') !== 'children') {
                $grownUps[] = $level;
                $stock[] = $own;
            }
        }

        $allSeats = $seats[EventSeating::ALL_SEATS] ?? null;
        $limits = $hybrid ? [] : [$places, $allSeats];
        if ($stock !== [] && ! in_array(null, $stock, true)) {
            $limits[] = self::sum($stock);
        }
        [$left, $total] = self::tightest($limits);
        $level = $grownUps !== [] && array_unique($grownUps) === [self::SOLD_OUT] ? self::SOLD_OUT : self::level($left, $total);
        $fullHere = $hybrid && (($places[0] ?? null) === 0 || ($allSeats[0] ?? null) === 0);

        return [
            'availability' => $level,
            'label' => match ($level) {
                self::AVAILABLE => EventWords::t('Tickets available'),
                self::LOW => "Only {$left} ".EventWords::t($left === 1 ? 'ticket' : 'tickets').' left',
                default => (string) self::label($level, $left),
            },
            'note' => $fullHere && $level !== self::SOLD_OUT ? 'In person is full: you can still join online.' : null,
            'sold_out' => $level === self::SOLD_OUT && $event->registrationClosedReason(ignoreFull: true) === null,
            'tickets' => $tickets,
        ];
    }

    /** of() when it can't be worked out: the event shows as before, booking still checks what is left. */
    public static function unknown(): array
    {
        return ['availability' => self::AVAILABLE, 'label' => EventWords::t('Tickets available'), 'note' => null, 'sold_out' => false, 'tickets' => []];
    }

    /**
     * The registration form's ticket lists with the sold-out ones shown but not choosable (a
     * bundle too, when a ticket inside is). Only for a form drawn now: not for a saved one.
     *
     * @param  array<int, array{availability: string, label: ?string}>  $tickets  of()'s
     */
    public static function inForm(array $fields, Event $event, array $tickets): array
    {
        $gone = array_keys(array_filter($tickets, fn (array $t) => $t['availability'] === self::SOLD_OUT));
        if ($gone === []) {
            return $fields;
        }
        foreach (EventProducts::tickets($event) as $ticket) {
            if ($ticket['bundle'] && array_intersect($ticket['ticket_ids'] ?? [], $gone) !== []) {
                $gone[] = (int) $ticket['product']->id;
            }
        }

        return self::markGone($fields, array_map('strval', $gone));
    }

    /** @param  string[]  $gone  product ids */
    private static function markGone(array $fields, array $gone): array
    {
        foreach ($fields as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (($value['id'] ?? null) === 'ticket' && is_array($value['options'] ?? null)) {
                $fields[$key]['options'] = array_map(fn (array $option) => in_array((string) ($option['value'] ?? ''), $gone, true)
                    ? ['label' => $option['label'].' · Sold out', 'disabled' => true] + $option
                    : $option, $value['options']);

                continue;
            }
            $fields[$key] = self::markGone($value, $gone);
        }

        return $fields;
    }

    private static function label(string $level, ?int $left): ?string
    {
        return match ($level) {
            self::SOLD_OUT => 'Sold out',
            self::LOW => "Only {$left} left",
            self::FILLING_FAST => 'Filling fast',
            default => null,
        };
    }

    /**
     * The limit with the fewest left (as few: the smaller one).
     *
     * @param  array<int, array{0: int, 1: int}|null>  $limits  [left, total]; null: no limit
     * @return array{0: ?int, 1: ?int}
     */
    private static function tightest(array $limits): array
    {
        $limits = array_filter($limits);
        sort($limits);

        return $limits[0] ?? [null, null];
    }

    /** @param  array<int|string, array{0: int, 1: int}>  $limits */
    private static function sum(array $limits): array
    {
        return [array_sum(array_column($limits, 0)), array_sum(array_column($limits, 1))];
    }
}
