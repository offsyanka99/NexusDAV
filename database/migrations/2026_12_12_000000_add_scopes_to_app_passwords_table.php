<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Null means calendars, contacts and files: every row from before this column.
     */
    public function up(): void
    {
        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->string('scopes', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_passwords', function (Blueprint $table): void {
            $table->dropColumn('scopes');
        });
    }
};
