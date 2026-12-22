<?php

use Illuminate\Database\Migrations\Migration;
use Iquesters\Foundation\Database\SchemaHardening;

/**
 * created_by / updated_by: a user's id, 0 for the system, empty when our code forgot to say who
 * (foundation Support\Author). Their foreign keys to users go (there is no user 0) and the
 * database fills in nothing by itself. The empty ones here meant the system: they become 0.
 */
return new class extends Migration
{
    private array $tables = [
        'events', 'event_sessions', 'event_venues', 'event_registration_person_metas',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table) {
            SchemaHardening::authors($table);
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            SchemaHardening::authorsBack($table);
        }
    }
};
