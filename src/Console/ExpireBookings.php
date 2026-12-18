<?php

namespace Iquesters\Event\Console;

use Illuminate\Console\Command;
use Iquesters\Event\Support\EventBooking;

/**
 * Every minute (scheduled by the module): registrations whose time to book ran out
 * (event setting booking_minutes) with no payment details sent are cancelled as
 * "Not paid in time", so their seats and places are free for others. Nothing to do
 * when the setting is 0.
 *
 *     php artisan event:expire-bookings
 */
class ExpireBookings extends Command
{
    protected $signature = 'event:expire-bookings';

    protected $description = 'Cancel registrations not paid in time (the time to book) and free their seats';

    public function handle(EventBooking $booking): int
    {
        $cancelled = 0;
        // In batches, until none is left (a busy minute can have more than one batch).
        do {
            $batch = $booking->expireDue();
            $cancelled += $batch;
        } while ($batch === 200);

        if ($cancelled > 0 || $this->output->isVerbose()) {
            $this->info("{$cancelled} ".($cancelled === 1 ? 'booking' : 'bookings').' not paid in time cancelled.');
        }

        return self::SUCCESS;
    }
}
