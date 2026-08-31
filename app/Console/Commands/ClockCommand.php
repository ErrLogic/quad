<?php

namespace App\Console\Commands;

use App\Services\HolidayService;
use App\Services\QuadrangService;
use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ClockCommand extends Command
{
    protected $signature = 'attendance:clock
                            {action : in or out}
                            {--window= : Fire at a random second inside HH:MM-HH:MM}
                            {--sleep : Wait out the remaining seconds so the stamp is not always at :00}';

    protected $description = 'Clock in or out on Quadrang, at a random minute inside a window';

    /**
     * The scheduler runs this every minute of the window, so the work is
     * guarded by cache flags: a day is attempted once, alerted about once.
     *
     * @throws ConnectionException
     */
    public function handle(QuadrangService $quadrang, HolidayService $holidays, TelegramService $telegram): int
    {
        $action = $this->argument('action');

        if (! in_array($action, ['in', 'out'], true)) {
            $this->error('Action must be "in" or "out".');

            return self::FAILURE;
        }

        $now = Carbon::now(config('quadrang.config.timezone'));
        $day = $now->toDateString();
        $done = "attendance:$action:done:$day";

        if (Cache::has($done)) {
            $this->info("Already handled clock-$action today.");

            return self::SUCCESS;
        }

        // Checked before anything else so the minutes before the drawn time
        // cost nothing at all.
        if (! $this->windowIsOpen($now, $action, $day)) {
            return self::SUCCESS;
        }

        if ($now->isWeekend() || $holidays->forDate($now)) {
            $this->info('Not a working day — nothing to do.');
            Cache::put($done, true, $now->copy()->endOfDay());

            return self::SUCCESS;
        }

        try {
            $result = $action === 'in' ? $quadrang->clockIn() : $quadrang->clockOut();
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());
            $this->alertOnce($telegram, $action, $day, $now, $e->getMessage());

            // Left unflagged on purpose: the scheduler retries next minute.
            return self::FAILURE;
        }

        Cache::put($done, true, $now->copy()->endOfDay());

        if ($result['changed']) {
            $telegram->send($this->message($action, $now, $result));
        }

        $this->info("Clock-$action: ".($result['changed'] ? 'done' : 'already in that state'));

        return self::SUCCESS;
    }

    /**
     * Spread the firing time across the window so the clock-in does not land
     * on the same minute every day. The minute is drawn once and cached, so
     * every run in the window agrees on it.
     */
    protected function windowIsOpen(Carbon $now, string $action, string $day): bool
    {
        $window = $this->option('window');

        if (! $window) {
            return true;
        }

        [$start, $end] = array_map('trim', explode('-', $window));

        $from = $now->copy()->setTimeFromTimeString($start)->startOfMinute();
        $to = $now->copy()->setTimeFromTimeString($end)->startOfMinute();

        $target = Cache::remember(
            "attendance:$action:target:$day",
            $now->copy()->endOfDay(),
            fn () => $from->copy()
                ->addSeconds(random_int(0, max(0, (int) $from->diffInSeconds($to))))
                ->format('H:i:s'),
        );

        $drawn = $now->copy()->setTimeFromTimeString($target);

        // Compared by minute, not by second. The scheduler only ever wakes at
        // :00, so a draw of 07:28:16 has to fire in the 07:28 run and sleep the
        // rest; comparing seconds would defer it to 07:29, which is the minute
        // the scheduler's own window filter drops.
        if ($now->lessThan($drawn->copy()->startOfMinute())) {
            $this->info("Waiting for $target WIB.");

            return false;
        }

        // The scheduler wakes on the minute, so without this the stamp always
        // lands at :00 seconds. Skipped once the drawn second has passed, which
        // is what a retry after a failed run looks like.
        if ($this->option('sleep') && $drawn->greaterThan($now)) {
            usleep((int) round($now->diffInSeconds($drawn) * 1_000_000));
        }

        return true;
    }

    /**
     * @param  array{state: string, latitude: string, longitude: string}  $result
     */
    protected function message(string $action, Carbon $now, array $result): string
    {
        $title = $action === 'in' ? '🟢 <b>Clock-In</b>' : '🔴 <b>Clock-Out</b>';

        return implode("\n", [
            $title,
            '🗓 '.$now->translatedFormat('l, d F Y'),
            '🕒 '.$now->format('H:i').' WIB',
            '📍 '.$result['latitude'].', '.$result['longitude'],
            '📌 Status: <code>'.$result['state'].'</code>',
        ]);
    }

    protected function alertOnce(TelegramService $telegram, string $action, string $day, Carbon $now, string $reason): void
    {
        $key = "attendance:$action:alerted:$day";

        if (Cache::has($key)) {
            return;
        }

        Cache::put($key, true, $now->copy()->endOfDay());

        $telegram->send(implode("\n", [
            '⚠️ <b>Clock-'.($action === 'in' ? 'In' : 'Out').' failed</b>',
            '🗓 '.$now->translatedFormat('l, d F Y').' '.$now->format('H:i').' WIB',
            '❗ '.$telegram->escape($reason),
            '',
            '<i>Retrying every minute until the window closes.</i>',
        ]));
    }
}
