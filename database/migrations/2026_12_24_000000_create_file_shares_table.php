<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A file or folder of one user's file home shared with another user in the
 * user portal (docs/guide.md, Sharing files and folders). `path` is relative
 * to the owner's home, in NFC, and follows a rename or a move; `path_hash`
 * is its SHA-256, for the unique key, since a path may be longer than an
 * index allows. `access` is SharingService::READ or READ_WRITE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('file_shares', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('sharee_id')->index()->constrained('users')->cascadeOnDelete();
            $table->text('path');
            $table->string('path_hash', 64);
            $table->unsignedSmallInteger('access');
            $table->timestamps();
            $table->unique(['owner_id', 'path_hash', 'sharee_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_shares');
    }
};
