<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Food handed out at an event, like a delivery: a row for each scan of a pass (created_at and
     * created_by: when and by whom), and under it a row for each person's meal, made when it is
     * given. What was booked is in event_registration_meals.
     */
    public function up(): void
    {
        if (! Schema::hasTable('event_meal_servings')) {
            Schema::create('event_meal_servings', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                $table->foreignId('registration_id')->constrained('event_registrations')->cascadeOnDelete();
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['registration_id', 'status']);
            });
        }

        if (! Schema::hasTable('event_meal_serving_items')) {
            Schema::create('event_meal_serving_items', function (Blueprint $table) {
                $table->id();
                $table->uuid('uid')->unique();
                $table->foreignId('meal_serving_id')->constrained('event_meal_servings')->cascadeOnDelete();
                // Whose it is, as in event_registration_people.position; null: the pass doesn't say who eats what.
                $table->unsignedSmallInteger('person')->nullable();
                // The kind's key, as in event_registration_meals.
                $table->string('meal', 191);
                $table->foreignId('status')->constrained('master_data')->restrictOnDelete();
                $table->dateTime('given_at');
                $table->unsignedBigInteger('given_by')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
                $table->index(['meal_serving_id', 'status']);
            });
        }

        foreach (['event_meal_serving_metas' => 'event_meal_servings', 'event_meal_serving_item_metas' => 'event_meal_serving_items'] as $metas => $of) {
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
        foreach (['event_meal_serving_item_metas', 'event_meal_serving_metas', 'event_meal_serving_items', 'event_meal_servings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
