<?php

namespace Iquesters\Event\Support;

use Carbon\Carbon;

/** What a change of time does to a room's sessions (AgendaTimes). */
final class AgendaTimesResult
{
    /**
     * @param  array<string, array{starts_at: Carbon, ends_at: ?Carbon}>  $times  the sessions that change: uid => their new time
     * @param  list<string>  $warnings  what the organiser should know; it can be saved
     * @param  ?string  $refused  why it can't be saved
     * @param  ?self  $move  the organiser must choose: with the later sessions moved …
     * @param  ?self  $keep  … or at their times, the next one shorter
     */
    public function __construct(
        public readonly array $times = [],
        public readonly array $warnings = [],
        public readonly ?string $refused = null,
        public readonly ?self $move = null,
        public readonly ?self $keep = null,
    ) {}

    public function mustChoose(): bool
    {
        return $this->move !== null;
    }
}
