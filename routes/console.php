<?php

use App\Jobs\ProbeDefaultQueue;
use App\Support\SendingQueue;
use Illuminate\Support\Facades\Schedule;

// Newsletter scheduled tasks
Schedule::command('newsletter:send-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('newsletter:process-pending')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('newsletter:process-bounces')->everyFifteenMinutes()->withoutOverlapping();

// Backup scheduled tasks
Schedule::command('backup:run')->daily()->at('03:00');
Schedule::command('backup:clean')->daily()->at('04:00');

// Updates: the one an administrator asked for starts within a minute; the nightly one
// runs while automatic updates are on (app:update, user menu → Updates).
Schedule::command('app:update pending')->everyMinute()->runInBackground();
Schedule::command('app:update apply --auto')->dailyAt(config('updates.time'))->runInBackground();

// Audit log retention and, for a day after the upgrade from 2.x, the correction of late legacy writes.
Schedule::command('activitylog:clean --force')->dailyAt('03:30');
Schedule::command('newsletter:prune-versions')->dailyAt('03:40');
Schedule::command('newsletter:prune-personal-data')->dailyAt('03:50');
Schedule::command('newsletter:send-reports')->dailyAt('07:00');
Schedule::command('newsletter:decide-ab-tests')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('newsletter:run-automations')->everyMinute()->withoutOverlapping();
Schedule::command('newsletter:upgrade --sweep')->everyFiveMinutes()->withoutOverlapping();

// Installations that come from 2.x: find out when a worker consumes the default queue.
Schedule::job(new ProbeDefaultQueue)->everyTenMinutes()->when(fn (): bool => SendingQueue::isLegacy());
