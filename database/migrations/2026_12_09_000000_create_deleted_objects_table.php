<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The trash of events, tasks, notes and contacts (PR 87): a copy of each
 * object a user or a client deleted, kept for the owner of its collection
 * until Keep deleted items (days) runs out. A row goes with its calendar or
 * address book. `body` is the stored text, binary like calendardata.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deleted_objects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 16);
            $table->foreignId('calendar_id')->nullable()->constrained('calendars')->cascadeOnDelete();
            $table->foreignId('addressbook_id')->nullable()->constrained('addressbooks')->cascadeOnDelete();
            $table->string('uri', 200);
            $table->string('uid', 200)->nullable();
            $table->string('title', 255)->nullable();
            $table->binary('body');
            $table->string('etag', 64)->nullable();
            $table->timestamp('deleted_at');
            $table->index(['user_id', 'kind', 'deleted_at']);
            $table->index('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deleted_objects');
    }
};
