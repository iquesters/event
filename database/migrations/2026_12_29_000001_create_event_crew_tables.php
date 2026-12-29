<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The crew of an event: a row for each person and event, and under it a row for each duty.
     * Name, email and mobile stay in their account. Every status and the duty are the id of a
     * master data row; the list event_crew_status has no "deleted", so a removed row is really
     * gone and the person can be added again (who was crew is in the activity log).
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_crew_members')) {
            Schema::create('event_crew_members', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                $table->foreignId('event_id')->constrained('events')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['event_id', 'user_id']);
            });
        }

        if (! Schema::hasTable('event_crew_duties')) {
            Schema::create('event_crew_duties', function (Blueprint $table) {
                $table->id();
                $table->foreignId('crew_member_id')->constrained('event_crew_members')->cascadeOnDelete();
                $table->foreignId('duty')->constrained('master_data')->restrictOnDelete();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->unique(['crew_member_id', 'duty']);
            });
        }

        foreach (['event_crew_member_metas' => 'event_crew_members', 'event_crew_duty_metas' => 'event_crew_duties'] as $metas => $of) {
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
        foreach (['event_crew_duty_metas', 'event_crew_member_metas', 'event_crew_duties', 'event_crew_members'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
