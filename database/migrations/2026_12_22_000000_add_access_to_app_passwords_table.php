<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * read_only: the password may read, never change (DAV and the agent
 * endpoint). kind: "dav" signs in to /dav only, "agent" to /mcp only (an AI
 * agent's token). Every row from before these columns is a full DAV password.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->boolean('read_only')->default(false);
            $table->string('kind', 16)->default('dav');
        });
    }

    public function down(): void
    {
        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->dropColumn(['read_only', 'kind']);
        });
    }
};
