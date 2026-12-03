<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automations: a sequence of steps each person goes through on their own clock, starting when they
 * confirm their subscription or receive a tag. A run is one person's place in one automation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('status', 10)->default('draft');
            $table->string('trigger', 20);
            $table->foreignUuid('trigger_tag_id')->nullable()->constrained('tags')->nullOnDelete();
            $table->json('steps');
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('automation_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->cascadeOnDelete();
            $table->foreignUuid('subscriber_id')->constrained('subscribers')->cascadeOnDelete();
            $table->unsignedSmallInteger('step')->default(0);
            $table->string('status', 10)->default('running');
            $table->timestamp('next_run_at')->nullable();
            $table->timestamps();

            $table->unique(['automation_id', 'subscriber_id']);
            $table->index(['status', 'next_run_at']);
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->boolean('is_automated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropColumn('is_automated');
        });

        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automations');
    }
};
