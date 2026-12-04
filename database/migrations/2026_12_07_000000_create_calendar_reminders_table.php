<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The next send of each ACTION:EMAIL alarm of an event (PR 99). A delayed
 * SendReminder job carries the row's id and fire time; the job deletes the
 * row before it sends, so a reminder is sent at most once, and a changed or
 * deleted event replaces or drops its rows, which turns the old jobs into
 * no-ops. `alarm` is the alarm's place among the event's email alarms;
 * `starts_at` the start of the occurrence it is for, in UTC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->constrained('calendars')->cascadeOnDelete();
            $table->string('object_uri', 200);
            $table->unsignedSmallInteger('alarm');
            $table->timestamp('fire_at');
            $table->timestamp('starts_at');
            $table->unique(['calendar_id', 'object_uri', 'alarm']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_reminders');
    }
};
