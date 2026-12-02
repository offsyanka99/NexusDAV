<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A task's PERCENT-COMPLETE (0 to 100), for the Tasks page. Rows are filled
 * by nexusdav:index-items, which rebuilds every row below the indexer's new
 * version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_index', function (Blueprint $table): void {
            $table->unsignedTinyInteger('percent_complete')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_index', function (Blueprint $table): void {
            $table->dropColumn('percent_complete');
        });
    }
};
