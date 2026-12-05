<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only calendar links: one secret address per calendar that serves its
 * events as an .ics file without a sign-in, for a subscription in another
 * calendar app. The token is found by its SHA-256 `token_hash`; `token`
 * holds it encrypted with the app key, so the owner can copy the link again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_links', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('calendar_id')->unique()->constrained('calendars')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_links');
    }
};
