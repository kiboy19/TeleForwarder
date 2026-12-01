<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('rajahemat:sync-tdlib-clients')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('rajahemat:reconcile-targets')
    ->everyTwoMinutes()
    ->withoutOverlapping();

Schedule::command('rajahemat:prune-previews')
    ->hourly()
    ->withoutOverlapping();
