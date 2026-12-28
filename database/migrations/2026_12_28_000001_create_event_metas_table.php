<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What only some events have, e.g. when its reminder went out. Its status is the id of a master data row (entity_status). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('event_metas')) {
            return;
        }
        Schema::create('event_metas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ref_parent')->constrained('events')->cascadeOnDelete();
            $table->string('meta_key', 191);
            $table->text('meta_value')->nullable();
            $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['ref_parent', 'meta_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_metas');
    }
};
