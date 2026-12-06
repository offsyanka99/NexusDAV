<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64);
            // '' is any language: a NULL would not be unique on either database.
            $table->string('locale', 16)->default('');
            $table->text('body');
            $table->timestamps();
            $table->unique(['name', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_templates');
    }
};
