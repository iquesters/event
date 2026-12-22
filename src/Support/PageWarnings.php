<?php

namespace Iquesters\Event\Support;

use ArrayObject;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * A page that goes on without something it couldn't read (no prices, no map): a warning for
 * developers, once for each page view, however many events the page shows.
 */
final class PageWarnings
{
    use Loggable;

    private const KEPT = 'event.page_warnings';

    /** @param  string  $what  the same for the same trouble, e.g. "prices" */
    public static function once(string $what, string $message, \Throwable $e, array $context = []): void
    {
        $app = app();
        $app->scopedIf(self::KEPT, fn () => new ArrayObject);
        $said = $app->make(self::KEPT);
        if (isset($said[$what])) {
            return;
        }
        $said[$what] = true;
        static::logWarning($message, $context + ['error' => $e->getMessage()]);
    }
}
