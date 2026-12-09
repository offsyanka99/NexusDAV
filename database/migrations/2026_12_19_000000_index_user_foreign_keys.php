<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL and SQLite do not index a foreign key by themselves: without
 * these, listing a user's app passwords and the cascade when a user or an
 * app password is deleted read the whole table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->index('user_id');
        });

        Schema::table('push_subscriptions', function (Blueprint $table): void {
            $table->index('user_id');
            $table->index('app_password_id');
        });
    }

    public function down(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
            $table->dropIndex(['app_password_id']);
        });

        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->dropIndex(['user_id']);
        });
    }
};
