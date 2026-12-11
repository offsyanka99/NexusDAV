<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A task's X-APPLE-SORT-ORDER, and the key the Tasks page sorts siblings
 * by. Rows are filled by nexusdav:index-items, which rebuilds every row
 * below the indexer's new version.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_index', function (Blueprint $table): void {
            $table->bigInteger('sort_order')->nullable();
            $table->bigInteger('sort_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_index', function (Blueprint $table): void {
            $table->dropColumn(['sort_order', 'sort_key']);
        });
    }
};
