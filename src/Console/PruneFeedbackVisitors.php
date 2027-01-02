<?php

namespace Iquesters\Event\Console;

use Illuminate\Console\Command;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Event\Models\EventFeedbackResponseMeta;
use Iquesters\Event\Support\FeedbackGuard;
use Iquesters\Foundation\Support\ConfProvider;

/** Every day: the IP address and browser of older feedback go (setting feedback_visitor_days), and keys that no longer work. */
class PruneFeedbackVisitors extends Command
{
    protected $signature = 'event:prune-feedback-visitors';

    protected $description = 'Delete the IP address and browser kept with older feedback';

    public function handle(): int
    {
        EventFeedbackResponseMeta::query()->where('meta_key', EventFeedbackResponse::KEY_HASH)
            ->where('created_at', '<', now()->subHours(FeedbackGuard::KEY_HOURS))->delete();

        $days = (int) ConfProvider::from(Module::EVENT)->feedback_visitor_days;
        if ($days > 0) {
            $deleted = EventFeedbackResponseMeta::query()->whereIn('meta_key', [EventFeedbackResponse::IP_ADDRESS, EventFeedbackResponse::USER_AGENT])
                ->where('created_at', '<', now()->subDays($days))->delete();
            $this->info("Deleted: {$deleted}");
        }

        return self::SUCCESS;
    }
}
