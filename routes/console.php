<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The audit chain (data-model.md §8; issue #76): verified nightly, anchored
// daily. Run by the scheduler on one server; a failure exits non-zero.
Schedule::command('gms:audit-verify')->dailyAt('01:10')->onOneServer();
Schedule::command('gms:audit-anchor')->dailyAt('01:40')->onOneServer();
