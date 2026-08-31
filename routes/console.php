<?php

use Illuminate\Support\Facades\Schedule;

$timezone = config('quadrang.config.timezone');

/*
 * The clock commands run every minute of their window and pick one random
 * second inside it to fire, so attendance is never stamped at exactly the
 * same time two days running. Weekends and holidays are skipped by the
 * command itself, which knows the Indonesian calendar.
 *
 * Two things about the chain below are load-bearing:
 *
 *  - timezone() must come before between(), because between() resolves the
 *    interval against Carbon::now($this->timezone) the moment it is called.
 *    Set afterwards it arrives too late, and the window silently falls back to
 *    config('app.timezone').
 *  - the interval runs one minute past the --window the command draws from.
 *    between() compares against a now() carrying microseconds, so the closing
 *    minute never matches and a draw inside it would never get a run.
 */
Schedule::command('attendance:clock in --window=07:00-07:29 --sleep')
    ->weekdays()
    ->everyMinute()
    ->timezone($timezone)
    ->between('07:00', '07:30')
    ->withoutOverlapping(10);

Schedule::command('attendance:clock out --window=16:35-17:30 --sleep')
    ->weekdays()
    ->everyMinute()
    ->timezone($timezone)
    ->between('16:35', '17:31')
    ->withoutOverlapping(10);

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
