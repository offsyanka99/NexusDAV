<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['calendars', 'addressbooks'] as $collections) {
            Schema::table($collections, function (Blueprint $table): void {
                $table->timestamp('last_accessed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['calendars', 'addressbooks'] as $collections) {
            Schema::table($collections, function (Blueprint $table): void {
                $table->dropColumn('last_accessed_at');
            });
        }
    }
};
