<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A trashed item belongs to exactly one calendar or address book (L-20), as
 * in item_index: a CHECK on PostgreSQL, triggers on SQLite (it cannot add a
 * CHECK to a table afterwards). A row that breaks it could not be restored
 * or shown, so it is deleted first.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('deleted_objects')
            ->where(fn ($query) => $query->whereNull('calendar_id')->whereNull('addressbook_id'))
            ->orWhere(fn ($query) => $query->whereNotNull('calendar_id')->whereNotNull('addressbook_id'))
            ->delete();

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE deleted_objects ADD CONSTRAINT deleted_objects_one_collection CHECK ((calendar_id IS NULL) <> (addressbook_id IS NULL))');

            return;
        }

        foreach (['INSERT', 'UPDATE'] as $event) {
            DB::statement('CREATE TRIGGER deleted_objects_one_collection_'.strtolower($event).' BEFORE '.$event.' ON deleted_objects '
                .'WHEN (NEW.calendar_id IS NULL) = (NEW.addressbook_id IS NULL) '
                ."BEGIN SELECT RAISE(ABORT, 'deleted_objects needs exactly one of calendar_id and addressbook_id'); END");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE deleted_objects DROP CONSTRAINT IF EXISTS deleted_objects_one_collection');

            return;
        }

        foreach (['insert', 'update'] as $event) {
            DB::statement('DROP TRIGGER IF EXISTS deleted_objects_one_collection_'.$event);
        }
    }
};
