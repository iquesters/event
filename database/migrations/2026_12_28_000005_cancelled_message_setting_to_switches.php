<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Enums\Module;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Messages;
use Iquesters\Foundation\Support\Settings\SettingsStore;
use Iquesters\Foundation\Support\Uid;

/**
 * The setting email_on_cancel (whether people get a message when they cancel their own
 * registration) goes: now only the switches in Notification settings say so. Today's result is
 * copied to them, in iquesters/notifications' table, where that module is or was installed:
 *
 *   it was off  the message is switched off for every organisation, by every channel
 *   it was on   the switches stay as they are
 *
 * The message itself starts off now. The platform's row (no organisation) says it for the whole
 * app: where that is on, it is on for every organisation without a switch of its own, new ones
 * too; where it is off, each organisation can switch it on.
 *
 * The stored value stays for one release: the version before reads it until it stops.
 */
return new class extends Migration
{
    private const MESSAGE = 'event.registration.cancelled';

    private const SETTING = 'email_on_cancel';

    public function up(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            return;
        }
        if (! filter_var(SettingsStore::get(Module::EVENT)[self::SETTING] ?? false, FILTER_VALIDATE_BOOL)) {
            $this->switchOff($this->rows());

            return;
        }

        $platform = $this->platform()->first(['active']);
        if ($platform && ! $platform->active) {
            // Off for everyone by a super admin, except where the wording is their own. Now an organisation's
            // own switch would count, so theirs go off too.
            $this->switchOff($this->rows()->where('channel', 'email')->whereNotNull('organisation_id')->where('customised', false));
        } elseif (! $platform && $email = Messages::get(self::MESSAGE)['email'] ?? null) {
            // No row yet meant on.
            DB::table('notification_templates')->insert([
                'uid' => Uid::make(), 'organisation_id' => null, 'type' => self::MESSAGE, 'channel' => 'email',
                'subject' => $email['subject'], 'body' => $email['body'], 'active' => true, 'customised' => false,
                'created_at' => now(), 'updated_at' => now(),
            ] + Author::system());
        }
    }

    /** The version before: its setting decides again, and an organisation's switch is off only where a person switched it off. */
    public function down(): void
    {
        if (! Schema::hasTable('notification_templates')) {
            return;
        }
        $stored = SettingsStore::get(Module::EVENT);
        // Saving the event settings since then dropped it.
        if (! isset($stored[self::SETTING]) && $this->platform()->value('active')) {
            SettingsStore::put(Module::EVENT, $stored + [self::SETTING => true]);
        }
        $this->rows()->where('channel', 'email')->where('active', false)->where('updated_by', Author::SYSTEM)->update(['active' => true, 'updated_at' => now()]);
    }

    private function rows(): Builder
    {
        return DB::table('notification_templates')->where('type', self::MESSAGE);
    }

    private function platform(): Builder
    {
        return $this->rows()->whereNull('organisation_id')->where('channel', 'email');
    }

    /** Only those that are on: who switched the others off stays known. */
    private function switchOff(Builder $rows): void
    {
        $rows->where('active', true)->update(['active' => false, 'updated_by' => Author::SYSTEM, 'updated_at' => now()]);
    }
};
