<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automations that look at what people do with the emails: a step that waits until an email is
 * opened or clicked (for a while at most), and a start for the people who have stopped opening.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('automations', function (Blueprint $table): void {
            $table->unsignedSmallInteger('trigger_inactive_days')->nullable();
            $table->unsignedSmallInteger('trigger_inactive_emails')->nullable();
        });

        Schema::table('automation_runs', function (Blueprint $table): void {
            // Set while the person is at a "wait for an open or a click" step: how long it waits at most.
            $table->timestamp('wait_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('automation_runs', function (Blueprint $table): void {
            $table->dropColumn('wait_until');
        });

        Schema::table('automations', function (Blueprint $table): void {
            $table->dropColumn(['trigger_inactive_days', 'trigger_inactive_emails']);
        });
    }
};
