<?php

namespace Iquesters\Event\Support;

use InvalidArgumentException;

/**
 * The numbered seats of a zone, as an organiser types them:
 *
 *   rows     "A-C: 10" (rows A, B and C have 10 seats each), one line for each
 *            group of rows; "AA: 12", "1-5: 8" and "D, F: 20" work too. Doubled
 *            letters run as a theatre's balcony rows do: "AA-DD" is AA, BB, CC, DD
 *            (and "AA-AD" is AA, AB, AC, AD)
 *   aisles   "5, 15": an aisle after seats 5 and 15
 *   blocked  "A1, B3-B5, F": seats (or a whole row) nobody can choose
 *   categories  "A-C: VIP; D-H: Gold": the price category of rows (others: the zone's)
 *   offsets  "B: 1; C-D: 2": rows that start further in, by so many seats (a row
 *            shorter at one end, a block that narrows)
 *
 * Round tables are written the same way, each table a row: "1-10: 8" is tables
 * 1 to 10 with 8 chairs each.
 */
final class SeatLayout
{
    public const MAX_SEATS = 10000;

    private const MAX_PER_ROW = 200;

    /**
     * @param  array<string, int>  $rows  row label => how many seats, front to back
     * @param  int[]  $aisles
     * @param  array<string, array<int, true>>  $blocked  row label => seat number => true
     * @param  array<string, string>  $rowCategories  row label => its price category
     * @param  array<string, int>  $rowOffsets  row label => how many seats further in it starts
     */
    private function __construct(public readonly array $rows, public readonly array $aisles, private readonly array $blocked, public readonly array $rowCategories = [], public readonly array $rowOffsets = []) {}

    /** @throws InvalidArgumentException with a message for the organiser */
    public static function parse(?string $rows, ?string $aisles = null, ?string $blocked = null, ?string $categories = null, ?string $offsets = null): self
    {
        $counts = [];
        foreach (preg_split('/[\r\n;]+/', (string) $rows, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^([A-Za-z0-9 ,-]+?)\s*[:=]\s*(\d{1,3})$/', $line, $m) || (int) $m[2] < 1 || (int) $m[2] > self::MAX_PER_ROW) {
                throw new InvalidArgumentException("\"{$line}\": write the rows, a colon and the seats in each, e.g. A-C: 10 (up to ".self::MAX_PER_ROW.' seats in a row).');
            }
            foreach (explode(',', $m[1]) as $part) {
                foreach (self::labels(trim($part), $line) as $label) {
                    if (isset($counts[$label])) {
                        throw new InvalidArgumentException("Row {$label} is there twice.");
                    }
                    $counts[$label] = (int) $m[2];
                }
            }
        }
        if ($counts === []) {
            throw new InvalidArgumentException('Write the rows and how many seats each has, e.g. A-C: 10.');
        }
        if (array_sum($counts) > self::MAX_SEATS) {
            throw new InvalidArgumentException('A zone has at most '.number_format(self::MAX_SEATS).' seats: split it into zones.');
        }

        preg_match_all('/\d+/', (string) $aisles, $found);
        $aisles = array_values(array_unique(array_map('intval', $found[0])));
        sort($aisles);

        return new self($counts, $aisles, self::blockedSeats($counts, (string) $blocked), self::categoriesOf($counts, (string) $categories), self::offsetsOf($counts, (string) $offsets));
    }

    /** A row's own price category, if it has one. */
    public function categoryOf(string $row): ?string
    {
        return $this->rowCategories[$row] ?? null;
    }

    /** How many seats further in a row starts (0: at the block's edge). */
    public function offsetOf(string $row): int
    {
        return $this->rowOffsets[$row] ?? 0;
    }

    public function has(string $row, int $number): bool
    {
        return $number >= 1 && $number <= ($this->rows[$row] ?? 0);
    }

    public function isBlocked(string $row, int $number): bool
    {
        return isset($this->blocked[$row][$number]);
    }

    /** @return int[] the seats of a row nobody can choose */
    public function blockedIn(string $row): array
    {
        return array_keys($this->blocked[$row] ?? []);
    }

    /**
     * The seats nobody can choose with one seat changed (a click on the venue's
     * plan), written as an organiser would: a whole row by its name ("F"), runs
     * of seats as "A5-A8", and a numbered row's seats one by one ("3-12").
     */
    public function blockedWith(string $row, int $number, bool $blocked): string
    {
        $all = $this->blocked;
        if ($blocked) {
            $all[$row][$number] = true;
        } else {
            unset($all[$row][$number]);
        }
        $parts = [];
        foreach ($this->rows as $label => $count) {
            $label = (string) $label;
            $seats = array_keys($all[$label] ?? []);
            if ($seats === []) {
                continue;
            }
            if (count($seats) === $count) {
                $parts[] = $label;

                continue;
            }
            sort($seats);
            foreach (self::runs($seats) as [$from, $to]) {
                if (ctype_digit($label)) {
                    foreach (range($from, $to) as $n) {
                        $parts[] = "{$label}-{$n}";
                    }
                } else {
                    $parts[] = $from === $to ? "{$label}{$from}" : "{$label}{$from}-{$label}{$to}";
                }
            }
        }

        return implode(', ', $parts);
    }

    /** The seats people can have. */
    public function capacity(): int
    {
        return array_sum($this->rows) - array_sum(array_map('count', $this->blocked));
    }

    /** "A-C" as A, B, C; "7" as 7. @return string[] */
    private static function labels(string $part, string $line): array
    {
        $part = strtoupper(str_replace(' ', '', $part));
        if (preg_match('/^([A-Z]{1,2}|\d{1,3})$/', $part)) {
            return [$part];
        }
        if (preg_match('/^(\d{1,3})-(\d{1,3})$/', $part, $m) && (int) $m[1] <= (int) $m[2]) {
            return array_map('strval', range((int) $m[1], (int) $m[2]));
        }
        // AA-DD: AA, BB, CC, DD (a balcony's rows), not AA, AB, … DD.
        if (preg_match('/^([A-Z])\1-([A-Z])\2$/', $part, $m) && $m[1] < $m[2]) {
            return array_map(fn (string $letter) => $letter.$letter, range($m[1], $m[2]));
        }
        if (preg_match('/^([A-Z]{1,2})-([A-Z]{1,2})$/', $part, $m) && [strlen($m[1]), $m[1]] <= [strlen($m[2]), $m[2]]) {
            for ($out = [$m[1]]; end($out) !== $m[2];) {
                $out[] = str_increment(end($out));
            }

            return $out;
        }
        throw new InvalidArgumentException("\"{$line}\": name the rows with letters or numbers, e.g. A-C: 10 or 1-5: 8.");
    }

    /** [1, 2, 3, 7] as [[1, 3], [7, 7]]. @param int[] $numbers sorted @return array<int, array{int, int}> */
    private static function runs(array $numbers): array
    {
        $runs = [];
        foreach ($numbers as $n) {
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last][1] === $n - 1) {
                $runs[$last][1] = $n;
            } else {
                $runs[] = [$n, $n];
            }
        }

        return $runs;
    }

    /** "A-C: VIP; D-H: Gold" as row => category. @return array<string, string> */
    private static function categoriesOf(array $rows, string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^([A-Za-z0-9 ,-]+?)\s*[:=]\s*(\S.{0,59})$/u', $line, $m)) {
                throw new InvalidArgumentException("\"{$line}\": write the rows, a colon and their category, e.g. A-C: VIP.");
            }
            foreach (explode(',', $m[1]) as $part) {
                foreach (self::labels(trim($part), $line) as $label) {
                    if (! isset($rows[$label])) {
                        throw new InvalidArgumentException("\"{$line}\": there is no row {$label}.");
                    }
                    $out[$label] = trim($m[2]);
                }
            }
        }

        return $out;
    }

    /** "B: 1; C-D: 2" as row => seats further in. @return array<string, int> */
    private static function offsetsOf(array $rows, string $text): array
    {
        $out = [];
        foreach (preg_split('/[\r\n;]+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('/^([A-Za-z0-9 ,-]+?)\s*[:=]\s*(\d{1,2})$/', $line, $m)) {
                throw new InvalidArgumentException("\"{$line}\": write the rows, a colon and how many seats further in they start, e.g. A-B: 2.");
            }
            foreach (explode(',', $m[1]) as $part) {
                foreach (self::labels(trim($part), $line) as $label) {
                    if (! isset($rows[$label])) {
                        throw new InvalidArgumentException("\"{$line}\": there is no row {$label}.");
                    }
                    $out[$label] = (int) $m[2];
                }
            }
        }

        return $out;
    }

    /** @return array<string, array<int, true>> */
    private static function blockedSeats(array $rows, string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', strtoupper($text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (isset($rows[$token])) {
                $out[$token] = array_fill_keys(range(1, $rows[$token]), true);

                continue;
            }
            // A5, A5-A8, A5-8; a numbered row: 3-12 (row 3, seat 12).
            if (! preg_match('/^([A-Z]{1,2})(\d{1,3})(?:-\1?(\d{1,3}))?$/', $token, $m) && ! preg_match('/^(\d{1,3})-(\d{1,3})$/', $token, $m)) {
                throw new InvalidArgumentException("\"{$token}\" isn't a seat: write seats like A1, or A5-A8.");
            }
            [$row, $from, $to] = [$m[1], (int) $m[2], (int) ($m[3] ?? $m[2])];
            if ($from < 1 || $to < $from || $to > ($rows[$row] ?? 0)) {
                throw new InvalidArgumentException("There is no seat {$token}.");
            }
            $out[$row] = ($out[$row] ?? []) + array_fill_keys(range($from, $to), true);
        }

        return $out;
    }
}
