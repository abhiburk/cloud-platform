<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Modules\Organizations\Domain\Activity;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Settle machine jobs and finish open CloudBill calls (run `php artisan schedule:work` locally, cron in production).
Schedule::command('platform:machines:sync')->everyMinute()->withoutOverlapping();
Schedule::command('platform:autoscale:sync')->everyMinute()->withoutOverlapping();   // autoscale groups and their members (docs/MACHINE_AUTOSCALING.md)
Schedule::command('platform:kubernetes:sync')->everyMinute()->withoutOverlapping();   // clusters: jobs, state, nodes (docs/KUBERNETES.md)
Schedule::command('platform:buckets:sync')->everyMinute()->withoutOverlapping();   // buckets being made (docs/OBJECT_STORAGE.md)
Schedule::command('platform:buckets:sync --sizes')->hourlyAt(55)->withoutOverlapping();   // every bucket's size, before the hour's usage
Schedule::command('platform:buckets:bill')->hourlyAt(5)->withoutOverlapping();   // the hours just ended: stored GB-hours to CloudBill
Schedule::command('platform:kubernetes:sync --versions')->hourlyAt(13)->withoutOverlapping();   // versions each cloud runs
// Development only: changing load on simulated autoscaling clusters, so their billing can be watched (docs/KUBERNETES.md).
Schedule::command('platform:simulator:autoscale')->everyFifteenMinutes()->environments(['local'])->withoutOverlapping();
Schedule::command('platform:cloud:reconcile')->everyFifteenMinutes()->withoutOverlapping();   // resources gone from the cloud (an hour missing) stop billing
Schedule::command('platform:services:sync')->everyMinute()->withoutOverlapping();
Schedule::command('platform:support:targets')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('platform:machines:metrics')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('platform:machines:bandwidth')->hourlyAt(7)->withoutOverlapping();   // the last full hour's traffic → CloudBill usage
Schedule::command('platform:organizations:close')->hourly()->withoutOverlapping();
Schedule::command('platform:machines:billing-switches')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('platform:quotas:alerts')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('platform:billing:trial-credits')->hourly()->withoutOverlapping();
Schedule::command('platform:billing:enforcement')->everyMinute()->withoutOverlapping();
Schedule::command('platform:billing:renewal-reminders')->dailyAt('04:30')->withoutOverlapping();
Schedule::command('platform:volumes:sync')->everyMinute()->withoutOverlapping();
Schedule::command('platform:networks:sync')->everyMinute()->withoutOverlapping();
Schedule::command('platform:cloud:health')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [Activity::class]])->daily();   // activity older than a year
Schedule::command('platform:admin:notify')->everyFiveMinutes()->withoutOverlapping();   // staff's bell: new work since the last check
Schedule::command('platform:announcements:send')->everyFiveMinutes()->withoutOverlapping();   // announcement reminders (Settings plan §7)
Schedule::command('platform:catalog:publish')->everyFiveMinutes()->withoutOverlapping();   // CloudBill ADR-0064: offerings for CloudBill to price
