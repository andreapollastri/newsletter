<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_fields', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('label', 120);
            $table->string('type', 16);
            $table->json('options')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('subscriber_field_values', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('subscriber_id')->constrained()->cascadeOnDelete();
            $table->foreignId('custom_field_id')->constrained()->cascadeOnDelete();
            // The value as text, plus the same value in a column that compares the way its type does.
            $table->text('value')->nullable();
            $table->decimal('value_number', 20, 6)->nullable();
            $table->date('value_date')->nullable();
            $table->timestamps();

            $table->unique(['subscriber_id', 'custom_field_id']);
            $table->index(['custom_field_id', 'value_number']);
            $table->index(['custom_field_id', 'value_date']);
        });

        Schema::create('segments', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('description')->nullable();
            $table->json('rules');
            $table->timestamps();
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->foreignId('segment_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('segment_id');
        });
        Schema::dropIfExists('segments');
        Schema::dropIfExists('subscriber_field_values');
        Schema::dropIfExists('custom_fields');
    }
};
