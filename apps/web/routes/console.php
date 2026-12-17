<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('rajahemat:sync-tdlib-clients')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('rajahemat:reconcile-targets')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('rajahemat:prune-previews')
    ->hourly()
    ->withoutOverlapping(30);
