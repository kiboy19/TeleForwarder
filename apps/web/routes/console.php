<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('rajahemat:sync-tdlib-clients')
    ->everyMinute()
    ->withoutOverlapping();
