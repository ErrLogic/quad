<?php

use Illuminate\Support\Facades\Schedule;

$timezone = config('quadrang.config.timezone');

/*
 * The clock commands run every minute of their window and pick one random
 * minute inside it to fire, so attendance is never stamped at exactly the
 * same time two days running. Weekends and holidays are skipped by the
 * command itself, which knows the Indonesian calendar.
 */
Schedule::command('attendance:clock in --window=07:00-07:29 --sleep')
    ->weekdays()
    ->everyMinute()
    ->between('07:00', '07:29')
    ->timezone($timezone)
    ->withoutOverlapping();

Schedule::command('attendance:clock out --window=16:35-17:30 --sleep')
    ->weekdays()
    ->everyMinute()
    ->between('16:35', '17:30')
    ->timezone($timezone)
    ->withoutOverlapping();

Schedule::command('timesheet:fill')
    ->monthlyOn(20, '18:00')
    ->timezone($timezone)
    ->withoutOverlapping();

/*
 * One API call per year is enough, but the lunar holidays are published as
 * tentative and shift when the SKB is confirmed, so the stored calendar is
 * refreshed monthly. Everything else reads the holidays table.
 */
Schedule::command('holidays:sync')
    ->monthlyOn(1, '03:00')
    ->timezone($timezone)
    ->withoutOverlapping();
