<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The space each user's files take, for the storage quota (PR 122): the
 * last count of the home plus every change since, and what the Trash holds.
 * `pending_*` are the changes made while a count runs, added to its result.
 * A row with `counted_at` null has not been counted yet. Not backed up: the
 * first count after a restore fills it again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_usage', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->bigInteger('bytes')->default(0);
            $table->bigInteger('files')->default(0);
            $table->bigInteger('trash_bytes')->default(0);
            $table->bigInteger('trash_files')->default(0);
            $table->bigInteger('pending_bytes')->default(0);
            $table->bigInteger('pending_files')->default(0);
            $table->timestamp('counted_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_usage');
    }
};
