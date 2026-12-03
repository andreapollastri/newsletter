<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit log: who did what, to what, from where (spatie/laravel-activitylog with request details).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            // Subjects have integer keys (users) or UUIDs (everything else): keys are kept as text.
            $table->string('subject_type')->nullable();
            $table->string('subject_id', 64)->nullable();
            $table->string('subject_label')->nullable();
            $table->string('event')->nullable()->index();
            $table->string('causer_type')->nullable();
            $table->string('causer_id', 64)->nullable();
            $table->string('causer_label')->nullable();
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->string('ip_address', 45)->nullable()->index();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id'], 'activity_log_subject_index');
            $table->index(['causer_type', 'causer_id'], 'activity_log_causer_index');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
