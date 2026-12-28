<?php

namespace Iquesters\Event\Support;

use Carbon\Carbon;

/**
 * The rules for changing a session's time on the day: what happens to the later ones in its room.
 * Plain calculation, no database.
 *
 * It gets the sessions of one room on one day in time order, without cancelled and ended ones:
 *
 *     ['uid' => …, 'title' => …, 'starts_at' => Carbon, 'ends_at' => ?Carbon, 'is_fixed' => bool, 'live' => bool]
 *
 * "ends_at" is when it is expected to end (EventAgendaSession::expectedEnd()). Free time is used first;
 * a fixed session never moves, and nothing after it does; nothing moves unless the organiser
 * chose so ("move"). "keep": the later ones keep their times, or, when it now runs into the next
 * one, that one starts later and ends as planned.
 */
final class AgendaTimes
{
    public const MOVE = 'move';

    public const KEEP = 'keep';

    /** @param ?Carbon $closes when the day closes, if it does */
    public function __construct(private readonly ?Carbon $closes = null) {}

    /**
     * One session ends at another time.
     *
     * @param  list<array{uid: string, title: string, starts_at: Carbon, ends_at: ?Carbon, is_fixed: bool, live: bool}>  $sessions
     * @param  ?string  $later  move, keep, or null: not chosen yet
     */
    public function change(array $sessions, string $uid, Carbon $newEnd, ?string $later): AgendaTimesResult
    {
        [$target, $after] = $this->split($sessions, $uid);
        if ($newEnd->lte($target['starts_at'])) {
            return new AgendaTimesResult(refused: 'It must end after it starts.');
        }
        if ($target['live'] && $newEnd->lte(Carbon::now())) {
            return new AgendaTimesResult(refused: 'It can\'t end before now.');
        }
        $times = [$uid => ['starts_at' => $target['starts_at'], 'ends_at' => $newEnd]];

        if ($target['ends_at'] && $newEnd->lte($target['ends_at'])) {
            $earlier = $this->shiftedEarlier($target, $after, (int) round($newEnd->diffInSeconds($target['ends_at'])));
            $keep = $this->result($sessions, $times);

            return match (true) {
                $earlier === [], $later === self::KEEP => $keep,
                $later === self::MOVE => $this->result($sessions, $times + $earlier),
                default => new AgendaTimesResult(move: $this->result($sessions, $times + $earlier), keep: $keep),
            };
        }

        $next = $after[0] ?? null;
        if (! $next || $newEnd->lte($next['starts_at'])) {
            return $this->result($sessions, $times);
        }
        if ($next['is_fixed']) {
            return $this->result($sessions, $times, [self::runsInto($target, $newEnd, $next)]);
        }

        return match ($later) {
            self::MOVE => $this->moved($sessions, $times, $target, $after),
            self::KEEP => $this->kept($sessions, $times, $next, $newEnd),
            default => new AgendaTimesResult(
                move: $this->moved($sessions, $times, $target, $after),
                keep: $this->kept($sessions, $times, $next, $newEnd),
            ),
        };
    }

    /** One session ended this many minutes early: the later ones, brought forward by as much. */
    public function endedEarly(array $sessions, string $uid, int $minutes): AgendaTimesResult
    {
        [$target, $after] = $this->split($sessions, $uid);

        return $this->result($sessions, $this->shiftedEarlier($target, $after, $minutes * 60));
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the session, and the planned ones after it */
    private function split(array $sessions, string $uid): array
    {
        $at = array_search($uid, array_column($sessions, 'uid'), true);

        return [$sessions[$at], array_values(array_filter(array_slice($sessions, $at + 1), fn (array $session) => ! $session['live']))];
    }

    /** Each later one starts earlier by as much, up to a fixed one or the first free time. */
    private function shiftedEarlier(array $target, array $after, int $seconds): array
    {
        $times = [];
        $end = $target['ends_at'];
        foreach ($after as $session) {
            if ($session['is_fixed'] || ! $end || $session['starts_at']->gt($end)) {
                break;
            }
            $end = $session['ends_at'];
            $times[$session['uid']] = ['starts_at' => $session['starts_at']->copy()->subSeconds($seconds), 'ends_at' => $end?->copy()->subSeconds($seconds)];
        }

        return $times;
    }

    /** Each later one starts when the one before it ends, until free time or a fixed one takes it up. */
    private function moved(array $sessions, array $times, array $target, array $after): AgendaTimesResult
    {
        $before = $target;
        $cursor = $times[$target['uid']]['ends_at'];
        $warnings = [];
        foreach ($after as $session) {
            if ($cursor === null || $session['starts_at']->gte($cursor)) {
                break;
            }
            if ($session['is_fixed']) {
                $warnings[] = self::runsInto($before, $cursor, $session);
                break;
            }
            $end = $session['ends_at'] ? $cursor->copy()->addSeconds((int) $session['starts_at']->diffInSeconds($session['ends_at'])) : null;
            $times[$session['uid']] = ['starts_at' => $cursor, 'ends_at' => $end];
            [$before, $cursor] = [$session, $end];
        }

        return $this->result($sessions, $times, $warnings);
    }

    /** The next one starts later and ends as planned. */
    private function kept(array $sessions, array $times, array $next, Carbon $newEnd): AgendaTimesResult
    {
        if ($next['ends_at'] && $newEnd->gte($next['ends_at'])) {
            return new AgendaTimesResult(refused: "{$next['title']} would have no time left.");
        }

        return $this->result($sessions, $times + [$next['uid'] => ['starts_at' => $newEnd, 'ends_at' => $next['ends_at']]]);
    }

    private function result(array $sessions, array $times, array $warnings = []): AgendaTimesResult
    {
        foreach ($sessions as $session) {
            $end = $times[$session['uid']]['ends_at'] ?? null;
            if ($end && $this->closes && $end->gt($this->closes)) {
                $warnings[] = "{$session['title']} ends after the day closes.";
            }
        }

        return new AgendaTimesResult($times, $warnings);
    }

    /** "Panel runs 10 min into Lunch." */
    private static function runsInto(array $session, Carbon $end, array $fixed): string
    {
        $minutes = (int) ceil($fixed['starts_at']->diffInSeconds($end) / 60);

        return "{$session['title']} runs {$minutes} min into {$fixed['title']}.";
    }
}
