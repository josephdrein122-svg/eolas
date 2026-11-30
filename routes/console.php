<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('renewals:horizon')
    ->dailyAt('06:00')
    ->withoutOverlapping(60)
    ->onOneServer();

Schedule::command('hosted-quotes:refresh')
    ->dailyAt('02:30')
    ->withoutOverlapping(60)
    ->onOneServer();

Schedule::command('automations:scan')
    ->hourly()
    ->withoutOverlapping(50)
    ->onOneServer();

Schedule::command('mailbox:sync')
    ->everyTwoMinutes()
    ->withoutOverlapping(10)
    ->onOneServer();
