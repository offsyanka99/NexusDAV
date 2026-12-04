<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One queued import of a calendar or an address book (PR 83). The last 30
 * rows of each user are kept; a factory reset empties the table. The file
 * itself is under the file storage's .meta directory, not in this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portal_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->unsignedBigInteger('collection_id');
            $table->string('collection_name', 255);
            $table->boolean('replace')->default(false);
            $table->string('status', 16);
            $table->boolean('cancel')->default(false);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('processed')->default(0);
            $table->json('result')->nullable();
            $table->string('summary', 255)->nullable();
            $table->timestamp('queued_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_imports');
    }
};
