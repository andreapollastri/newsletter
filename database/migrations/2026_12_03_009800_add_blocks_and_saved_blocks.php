<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The block editor: a message written in blocks keeps them next to the HTML they produce, and a
 * block worth reusing can be saved with a name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->json('blocks')->nullable();
        });

        Schema::create('saved_blocks', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('block');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_blocks');

        Schema::table('messages', function (Blueprint $table): void {
            $table->dropColumn('blocks');
        });
    }
};
