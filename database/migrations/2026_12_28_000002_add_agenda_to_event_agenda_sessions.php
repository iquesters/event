<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Running the agenda: what was pressed for a session (the id of a master data row,
     * event_agenda_session_status; null: planned) and whether its time stays when others move.
     * And the key in the agenda screen's link.
     */
    public function up(): void
    {
        Schema::table('event_agenda_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('event_agenda_sessions', 'status')) {
                $table->foreignId('status')->nullable()->after('online_url');
            }
            if (! Schema::hasColumn('event_agenda_sessions', 'is_fixed')) {
                $table->boolean('is_fixed')->default(false)->after('status');
            }
        });

        // By themselves: it may have stopped just after the column was made.
        if (! in_array(['status'], array_column(Schema::getForeignKeys('event_agenda_sessions'), 'columns'), true)) {
            Schema::table('event_agenda_sessions', fn (Blueprint $table) => $table->foreign('status')->references('id')->on('master_data')->restrictOnDelete());
        }

        if (! Schema::hasColumn('events', 'agenda_key')) {
            Schema::table('events', fn (Blueprint $table) => $table->string('agenda_key', 32)->nullable());
        }
        if (! Schema::hasIndex('events', ['agenda_key'], 'unique')) {
            Schema::table('events', fn (Blueprint $table) => $table->unique('agenda_key'));
        }
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropUnique(['agenda_key']);
            $table->dropColumn('agenda_key');
        });
        Schema::table('event_agenda_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('status');
            $table->dropColumn('is_fixed');
        });
    }
};
