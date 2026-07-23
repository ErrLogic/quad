<?php

namespace App\Console\Commands;

use App\Services\QuadrangService;
use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;
use Throwable;

class FillTimeSheetCommand extends Command
{
    protected $signature = 'timesheet:fill {--task= : Description to write on every task}';

    protected $description = 'Create the current month timesheet on Quadrang and fill every working day';

    /**
     * @throws ConnectionException
     */
    public function handle(QuadrangService $quadrang, TelegramService $telegram): int
    {
        $task = $this->option('task') ?: config('quadrang.config.default_task');
        $now = Carbon::now(config('quadrang.config.timezone'));

        try {
            $quadrang->createTimeSheet();

            $timeSheetId = $quadrang->findCurrentTimeSheetId($quadrang->getCurrentTimeSheet()->body());

            if ($timeSheetId === null) {
                throw new RuntimeException('Timesheet for the current month was not found.');
            }

            $result = $quadrang->createTask($timeSheetId, $task);
        } catch (RuntimeException|Throwable $e) {
            $this->error($e->getMessage());

            $telegram->send(implode("\n", [
                '⚠️ <b>Timesheet failed</b>',
                '🗓 '.$now->translatedFormat('F Y'),
                '❗ '.$telegram->escape($e->getMessage()),
            ]));

            return self::FAILURE;
        }

        $telegram->send($this->message($now, $task, $result, $telegram));

        $this->info("Created {$result['created']}, skipped {$result['skipped']}, holidays {$result['holidays']}, failed {$result['failed']}.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    protected function message(Carbon $now, string $task, array $result, TelegramService $telegram): string
    {
        $lines = [
            $result['failed'] > 0 ? '⚠️ <b>Timesheet partially filled</b>' : '📋 <b>Timesheet filled</b>',
            '🗓 '.$now->translatedFormat('F Y').' — timesheet <code>#'.$result['timesheet_id'].'</code>',
            '',
            '✅ Created: <b>'.$result['created'].'</b>',
            '⏭ Already filled: '.$result['skipped'],
            '🎌 Holidays skipped: '.$result['holidays'],
            '❌ Failed: '.$result['failed'],
            '',
            '📝 '.$telegram->escape($task),
        ];

        foreach ($result['holiday_dates'] as $holiday) {
            $lines[] = '   🎌 '.$holiday['date'].' — '.$telegram->escape($holiday['name']);
        }

        foreach (array_slice($result['failures'], 0, 10) as $failure) {
            $lines[] = '   ❌ '.$failure['date'].' — '.$telegram->escape($failure['reason']);
        }

        return implode("\n", $lines);
    }
}
