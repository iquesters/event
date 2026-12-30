<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Iquesters\Event\Models\EventPersonCheckIn;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\Support\Uid;

return new class extends Migration
{
    private ?int $checkedIn = null;

    /**
     * Who came, person by person: a row for each person of a pass at a place (a day's entrance, a
     * limited session's door, or, without days, the event). Until now a pass was checked in as a
     * whole; those check-ins are copied, one row for each person. The pass keeps the time its
     * first person came (event_registrations.checked_in_at). event_day_checkins and
     * event_agenda_session_reservations.checked_in_at aren't used any more.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_person_checkins')) {
            Schema::create('event_person_checkins', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                // Which of the pass's people, as in event_registration_people.position (0: who registered). A free pass names only that one.
                $table->unsignedSmallInteger('person');
                $table->foreignId('day_id')->nullable()->constrained('event_days')->cascadeOnDelete();
                $table->foreignId('agenda_session_id')->nullable()->constrained('event_agenda_sessions')->cascadeOnDelete();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->dateTime('checked_in_at');
                $table->unsignedBigInteger('checked_in_by')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['registration_id', 'status']);
            });
        }

        if (! Schema::hasTable('event_person_checkin_metas')) {
            Schema::create('event_person_checkin_metas', function (Blueprint $table) {
                $table->id();
                $table->foreignId('ref_parent')->constrained('event_person_checkins')->cascadeOnDelete();
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['ref_parent', 'meta_key']);
            });
        }

        // On each day; at a session's door (as many people as seats); then those without days.
        $this->copy(DB::table('event_day_checkins as was')->select('was.id', 'was.registration_id', 'was.day_id', 'was.checked_in_at', 'was.checked_in_by'), 'was.id');
        $this->copy(DB::table('event_agenda_session_reservations as was')->whereNotNull('was.checked_in_at')
            ->select('was.id', 'was.registration_id', 'was.session_id as agenda_session_id', 'was.checked_in_at', 'was.seats'), 'was.id');
        $this->copy(DB::table('event_registrations as was')->whereNotNull('was.checked_in_at')
            ->whereNotExists(fn ($q) => $q->from('event_day_checkins as days')->whereColumn('days.registration_id', 'was.id'))
            ->select('was.id', 'was.id as registration_id', 'was.checked_in_at'), 'was.id');
    }

    /** A pass's people in one insert: stopped halfway, a pass is there or it isn't. */
    private function copy($passes, string $key): void
    {
        $passes->orderBy($key)->chunkById(200, function ($rows) {
            $guests = DB::table('event_registrations')->whereIn('id', $rows->pluck('registration_id'))->pluck('guests', 'id');
            $online = DB::table('event_registration_people')->whereIn('registration_id', $rows->pluck('registration_id'))
                ->where('attend_mode', 'online')->get(['registration_id', 'position'])->groupBy('registration_id')->map->pluck('position');
            foreach ($rows as $row) {
                $place = ['day_id' => $row->day_id ?? null, 'agenda_session_id' => $row->agenda_session_id ?? null];
                if (DB::table('event_person_checkins')->where(['registration_id' => $row->registration_id] + $place)->exists()) {
                    continue;
                }
                $everyone = range(0, (int) ($guests[$row->registration_id] ?? 0));
                // Those joining online didn't come, unless the whole pass is online.
                $came = array_values(array_diff($everyone, ($online[$row->registration_id] ?? collect())->all())) ?: $everyone;
                $by = $row->checked_in_by ?? null;
                DB::table('event_person_checkins')->insert(array_map(fn (int $person) => [
                    'uid' => Uid::make(),
                    'registration_id' => $row->registration_id,
                    'person' => $person,
                    'status' => $this->checkedIn(),
                    'checked_in_at' => $row->checked_in_at,
                    'checked_in_by' => $by,
                    'created_by' => $by ?? 0,
                    'updated_by' => $by ?? 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ] + $place, isset($row->seats) ? array_slice($came, 0, max(1, (int) $row->seats)) : $came));
            }
        }, $key, 'id');
    }

    /** The status's id; the list is made here when there is something to copy (the seeder comes after the migrations). */
    private function checkedIn(): int
    {
        if ($this->checkedIn === null) {
            MasterList::seed(EventPersonCheckIn::STATUS_LIST);
            $this->checkedIn = MasterList::id(EventPersonCheckIn::STATUS_LIST, EventPersonCheckIn::CHECKED_IN);
        }

        return $this->checkedIn;
    }

    public function down(): void
    {
        Schema::dropIfExists('event_person_checkin_metas');
        Schema::dropIfExists('event_person_checkins');
    }
};
