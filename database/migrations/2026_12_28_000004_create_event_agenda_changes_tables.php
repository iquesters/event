<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The history of running an agenda, for Undo and to see how the day ran: a row for each
     * press, and under it a row for each session it changed, before and after. Every status and
     * the action are the id of a master data row. Created by: who pressed.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_agenda_changes')) {
            Schema::create('event_agenda_changes', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                // The day it was pressed on; it knows the event.
                $table->foreignId('day_id')->constrained('event_days')->cascadeOnDelete();
                $table->foreignId('room_id')->nullable()->constrained('event_rooms')->nullOnDelete();
                // The session whose button was pressed.
                $table->foreignId('session_id')->nullable()->constrained('event_agenda_sessions')->nullOnDelete();
                $table->foreignId('action')->constrained('master_data')->restrictOnDelete();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['day_id', 'room_id', 'id']);
            });
        }

        if (! Schema::hasTable('event_agenda_change_sessions')) {
            Schema::create('event_agenda_change_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('change_id')->constrained('event_agenda_changes')->cascadeOnDelete();
                $table->foreignId('session_id')->constrained('event_agenda_sessions')->cascadeOnDelete();
                // Null: an older session nobody pressed a button for yet (planned).
                $table->foreignId('before_status')->nullable()->constrained('master_data')->restrictOnDelete();
                $table->foreignId('after_status')->constrained('master_data')->restrictOnDelete();
                $table->dateTime('before_starts_at');
                $table->dateTime('after_starts_at');
                $table->dateTime('before_ends_at')->nullable();
                $table->dateTime('after_ends_at')->nullable();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->timestamps();
                $table->unique(['change_id', 'session_id']);
            });
        }

        foreach (['event_agenda_change_metas' => 'event_agenda_changes', 'event_agenda_change_session_metas' => 'event_agenda_change_sessions'] as $metas => $of) {
            if (Schema::hasTable($metas)) {
                continue;
            }
            Schema::create($metas, function (Blueprint $table) use ($of) {
                $table->id();
                $table->foreignId('ref_parent')->constrained($of)->cascadeOnDelete();
                $table->string('meta_key', 191);
                $table->text('meta_value')->nullable();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['ref_parent', 'meta_key']);
            });
        }
    }

    public function down(): void
    {
        foreach (['event_agenda_change_session_metas', 'event_agenda_change_metas', 'event_agenda_change_sessions', 'event_agenda_changes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
