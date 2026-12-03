<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A public tag — a category people choose at sign-up and can leave on its own — gets a name for the
 * public in each language: `{"it": "Tecnologia", "en": "Technology"}`. The name of the tag stays the
 * one used inside the application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->json('public_names')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tags', function (Blueprint $table): void {
            $table->dropColumn('public_names');
        });
    }
};
