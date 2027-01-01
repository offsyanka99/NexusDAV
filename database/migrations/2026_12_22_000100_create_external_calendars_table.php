<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A calendar whose events are a read-only copy of a feed published
 * elsewhere (docs/apps/calendar.md, External calendars). One row per
 * calendar, deleted with it. `url` is encrypted with APP_KEY: a feed
 * address often carries a secret. `last_error` is a fixed reason, never
 * what the remote server answered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->unique()->constrained('calendars')->cascadeOnDelete();
            $table->text('url');
            $table->string('etag', 255)->nullable();
            $table->string('last_modified', 100)->nullable();
            $table->unsignedInteger('refresh_minutes')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->string('last_error', 100)->nullable();
            $table->unsignedInteger('failures')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_calendars');
    }
};
