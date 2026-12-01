<?php

namespace Iquesters\Event\Console;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Iquesters\Event\Models\Event;

/**
 * Once, after updating: events made before their times were stored in UTC
 * (times_utc = false) had them stored as typed, in the app's local time. This
 * converts each one's start, end and registration closing to UTC (and its
 * tickets' "on sale until", which was copied from them), then marks it. Safe to
 * run again: converted events are skipped.
 *
 *     php artisan event:times-to-utc Asia/Kolkata --dry-run
 *     php artisan event:times-to-utc Asia/Kolkata
 */
class TimesToUtc extends Command
{
    protected $signature = 'event:times-to-utc
        {zone : The time zone the existing events were typed in, e.g. Asia/Kolkata}
        {--dry-run : Show what would change, change nothing}';

    protected $description = 'Convert the times of events made before UTC storage (typed in the given zone) to UTC, once';

    private const FIELDS = ['starts_at', 'ends_at', 'registration_closes_at'];

    public function handle(): int
    {
        $zone = (string) $this->argument('zone');
        if (! in_array($zone, \DateTimeZone::listIdentifiers(), true)) {
            $this->error("Not a time zone: {$zone} (e.g. Asia/Kolkata).");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $utc = fn (?string $raw) => $raw === null ? null : Carbon::parse($raw, $zone)->utc()->format('Y-m-d H:i:s');

        $rows = [];
        Event::query()->where('times_utc', false)->orderBy('id')->each(function (Event $event) use ($utc, $dry, &$rows) {
            $old = [];
            $new = [];
            foreach (self::FIELDS as $field) {
                $old[$field] = $event->getRawOriginal($field);
                $new[$field] = $utc($old[$field]);
            }
            $rows[] = [$event->id, $event->title, $old['starts_at'], $new['starts_at']];
            if ($dry) {
                return;
            }

            DB::transaction(function () use ($event, $old, $new) {
                // Its tickets' "on sale until" was copied from its closing (or start) time.
                $copied = $old['registration_closes_at'] ?? $old['starts_at'];
                $productIds = collect((array) (((array) $event->paid_settings)['tickets'] ?? []))->pluck('product_id')->filter()->all();
                if ($productIds && $copied && class_exists(\Iquesters\Commerce\Models\Product::class)) {
                    DB::table((new \Iquesters\Commerce\Models\Product)->getTable())
                        ->whereIn('id', $productIds)->where('sale_until', $copied)
                        ->update(['sale_until' => $new['registration_closes_at'] ?? $new['starts_at']]);
                }
                DB::table($event->getTable())->where('id', $event->id)->where('times_utc', false)
                    ->update($new + ['times_utc' => true]);
            });
        });

        if ($rows === []) {
            $this->info('Nothing to convert: every event already has its times in UTC.');

            return self::SUCCESS;
        }
        $this->table(['Id', 'Event', 'Start (as typed)', 'Start (UTC)'], $rows);
        $this->info(($dry ? 'Would convert ' : 'Converted ').count($rows)." event(s) from {$zone} to UTC.".($dry ? ' Nothing changed (dry run).' : ''));

        return self::SUCCESS;
    }
}
