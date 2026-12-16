<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A template made in the gallery keeps its design — layout, light, dark or automatic appearance,
 * colours, fonts, logo, links — so that the Design panel can change it without touching the HTML, and
 * the blocks of the messages that use it take its colours.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table): void {
            $table->json('design')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table): void {
            $table->dropColumn('design');
        });
    }
};
