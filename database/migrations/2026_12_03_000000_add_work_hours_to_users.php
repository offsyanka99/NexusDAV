<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The user's working hours (PR 69): the calendar shades the hours outside
 * them. Null means the default, 9 to 17.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->unsignedTinyInteger('work_hours_start')->nullable();
            $table->unsignedTinyInteger('work_hours_end')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['work_hours_start', 'work_hours_end']);
        });
    }
};
