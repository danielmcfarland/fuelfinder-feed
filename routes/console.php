<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('fuelfinder:fetch')
    ->cron(config('fuelfinder.fetch_cron'))
    ->withoutOverlapping(120);

Schedule::command('fuelfinder:prune')
    ->cron(config('fuelfinder.prune_cron'))
    ->withoutOverlapping(120);
