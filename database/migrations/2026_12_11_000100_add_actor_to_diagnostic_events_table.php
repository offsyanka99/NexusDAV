<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The admin who changed an account, on the Account changes rows of
 * Diagnostics (PR 107). Empty on every other row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('diagnostic_events', function (Blueprint $table): void {
            $table->string('actor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('diagnostic_events', function (Blueprint $table): void {
            $table->dropColumn('actor');
        });
    }
};
