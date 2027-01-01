<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A passkey signs in to the admin panel and the user portal
 * (docs/guide.md, Passkeys). `credential` is the public key record;
 * `credential_hash` is the SHA-256 of the credential ID, for the lookup at
 * sign-in. `user_handle` is the random ID the authenticator stores for the
 * account, the same for all of one user's passkeys. No secret is stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->index()->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('credential_hash', 64)->unique();
            $table->string('user_handle', 100);
            $table->text('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
