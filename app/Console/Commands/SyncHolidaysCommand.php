<?php

namespace App\Console\Commands;

use App\Services\HolidayService;
use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

class SyncHolidaysCommand extends Command
{
    protected $signature = 'holidays:sync {--year=* : Years to sync, defaulting to this one and the next}';

    protected $description = 'Refresh the stored Indonesian holiday calendar';

    /**
     * @throws ConnectionException
     */
    public function handle(HolidayService $holidays, TelegramService $telegram): int
    {
        $now = Carbon::now(config('quadrang.config.timezone'));

        // December needs next year's calendar before January arrives.
        $years = $this->option('year') ?: [$now->year, $now->year + 1];
        $synced = [];

        foreach ($years as $year) {
            try {
                $count = $holidays->sync((int) $year);
            } catch (Throwable $e) {
                $this->error("$year: ".$e->getMessage());

                $telegram->send(implode("\n", [
                    '⚠️ <b>Holiday sync failed</b>',
                    '🗓 '.$year,
                    '❗ '.$telegram->escape($e->getMessage()),
                ]));

                return self::FAILURE;
            }

            $synced[$year] = $count;
            $this->info("$year: $count entries.");
        }

        return self::SUCCESS;
    }
}
