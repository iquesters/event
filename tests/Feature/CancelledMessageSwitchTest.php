<?php

namespace Iquesters\Event\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Tests\TestCase;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Settings\SettingsStore;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Testing\StopsMigrations;

/**
 * The setting email_on_cancel is gone: what it did is copied to the switches of iquesters/notifications,
 * whose table is made here as that module leaves it (it isn't installed in these tests).
 */
class CancelledMessageSwitchTest extends TestCase
{
    use StopsMigrations;

    private const MESSAGE = 'event.registration.cancelled';

    /** A person who switched something by hand. */
    private const PERSON = 7;

    private function copy(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_12_28_000005_cancelled_message_setting_to_switches.php';
    }

    /** The table of the switches, with another message that must stay as it is. */
    private function switches(): void
    {
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->string('uid', 36)->unique();
            $table->unsignedBigInteger('organisation_id')->nullable();
            $table->string('type', 100);
            $table->string('channel', 16);
            $table->string('subject')->nullable();
            $table->text('body');
            $table->boolean('active')->default(true);
            $table->boolean('customised')->default(false);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
        $this->row(null, true, ['type' => 'event.registration.expired']);
        $this->row(1, true, ['type' => 'event.registration.expired']);
    }

    private function row(?int $organisation, bool $active, array $extra = []): void
    {
        DB::table('notification_templates')->insert($extra + [
            'uid' => Uid::make(), 'organisation_id' => $organisation, 'type' => self::MESSAGE, 'channel' => 'email', 'subject' => 'Cancelled', 'body' => 'As you asked',
            'active' => $active, 'customised' => false, 'created_at' => '2026-12-18 10:00:00', 'updated_at' => '2026-12-18 10:00:00',
        ] + Author::system());
    }

    /** What the app had, as version 1.15.0 stored it (only what differs from off). */
    private function setting(bool $on): void
    {
        SettingsStore::put(Module::EVENT, ['booking_minutes' => 25] + ($on ? ['email_on_cancel' => true] : []));
    }

    /** @return array<string, bool> "organisation channel" => on; the platform's is 0 */
    private function on(): array
    {
        $this->assertSame([true, true], DB::table('notification_templates')->where('type', '!=', self::MESSAGE)->pluck('active')->map(fn ($on) => (bool) $on)->all());

        return DB::table('notification_templates')->where('type', self::MESSAGE)->orderBy('id')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->organisation_id.' '.$row->channel => (bool) $row->active])->all();
    }

    public function test_where_it_was_off_every_switch_goes_off(): void
    {
        $this->switches();
        $this->setting(false);
        $this->row(null, true);
        $this->row(1, true);
        $this->row(1, true, ['channel' => 'whatsapp']);
        $this->row(2, false, ['updated_by' => self::PERSON]);
        $this->row(3, true, ['customised' => true, 'updated_by' => self::PERSON]);
        $this->stopAndRunAgain($this->copy(), '/^update `notification_templates`/');
        $off = ['0 email' => false, '1 email' => false, '1 whatsapp' => false, '2 email' => false, '3 email' => false];
        $this->assertSame($off, $this->on());

        // Run twice: nothing more to change. The wording stays, and who switched it off.
        $rows = fn () => DB::table('notification_templates')->orderBy('id')->get()->toArray();
        $before = $rows();
        $this->travel(1)->hours();
        $this->copy()->up();
        $this->assertEquals($before, $rows());
        $this->assertSame([self::PERSON, 1], [
            (int) DB::table('notification_templates')->where('organisation_id', 2)->value('updated_by'),
            (int) DB::table('notification_templates')->where('organisation_id', 3)->value('customised'),
        ]);

        // Going back: the setting (still off) decides again, so nobody gets it; whoever switched it off keeps that. WhatsApp starts off.
        $this->copy()->down();
        $this->assertSame(['0 email' => true, '1 email' => true, '1 whatsapp' => false, '2 email' => false, '3 email' => true], $this->on());
        $this->assertSame(['booking_minutes' => 25], SettingsStore::get(Module::EVENT));
        $this->copy()->up();
        $this->assertSame($off, $this->on());
    }

    public function test_where_it_was_on_the_switches_stay_as_they_are(): void
    {
        $this->switches();
        $this->setting(true);
        $this->row(null, true);
        $this->row(1, true);
        $this->row(1, true, ['channel' => 'whatsapp']);
        $this->row(2, false, ['updated_by' => self::PERSON]);
        $before = DB::table('notification_templates')->get()->toArray();
        $this->copy()->up();
        $this->assertEquals($before, DB::table('notification_templates')->get()->toArray());
        // The version before reads it until it stops.
        $this->assertSame(['booking_minutes' => 25, 'email_on_cancel' => true], SettingsStore::get(Module::EVENT));

        // Going back after the event settings were saved, which drops it: it is on again.
        SettingsStore::put(Module::EVENT, ['booking_minutes' => 30]);
        $this->copy()->down();
        $this->assertSame(['booking_minutes' => 30, 'email_on_cancel' => true], SettingsStore::get(Module::EVENT));
        $this->assertEquals($before, DB::table('notification_templates')->get()->toArray());
    }

    public function test_where_it_was_on_and_the_platform_has_no_row_yet_it_gets_one(): void
    {
        $this->switches();
        $this->setting(true);
        $this->copy()->up();
        $this->copy()->up();
        $this->assertSame(['0 email' => true], $this->on());
        $row = DB::table('notification_templates')->where('type', self::MESSAGE)->sole();
        $this->assertSame(['Your registration for {{event}} is cancelled', 0, 0, 0], [$row->subject, (int) $row->customised, $row->created_by, $row->updated_by]);
        $this->assertStringContainsString('As you asked', $row->body);
    }

    public function test_where_a_super_admin_had_switched_it_off_for_everyone_it_stays_off(): void
    {
        $this->switches();
        $this->setting(true);
        $this->row(null, false, ['updated_by' => self::PERSON]);
        $this->row(1, true);
        // With their own wording it went out.
        $this->row(2, true, ['customised' => true, 'updated_by' => self::PERSON]);
        $this->row(3, true, ['channel' => 'whatsapp']);
        $this->copy()->up();
        $this->assertSame(['0 email' => false, '1 email' => false, '2 email' => true, '3 whatsapp' => true], $this->on());
        $this->copy()->down();
        $this->assertSame(['0 email' => false, '1 email' => true, '2 email' => true, '3 whatsapp' => true], $this->on());
    }

    public function test_an_app_without_notifications(): void
    {
        $this->setting(true);
        $this->copy()->up();
        $this->copy()->down();
        $this->assertFalse(Schema::hasTable('notification_templates'));
        $this->assertSame(['booking_minutes' => 25, 'email_on_cancel' => true], SettingsStore::get(Module::EVENT));
    }
}
