<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A calendar whose events the server makes from the birthdays in address
 * books (PR 92 of the Version 2 plan). One row per calendar, deleted with it.
 * `addressbook_ids` is a JSON list of the address books the owner chose.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('birthday_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->unique()->constrained('calendars')->cascadeOnDelete();
            $table->text('addressbook_ids');
            $table->timestamp('last_refreshed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('birthday_calendars');
    }
};
