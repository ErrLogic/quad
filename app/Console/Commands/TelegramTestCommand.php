<?php

namespace App\Console\Commands;

use App\Services\TelegramService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class TelegramTestCommand extends Command
{
    protected $signature = 'telegram:test';

    protected $description = 'Send a sample report to check the bot token and chat id';

    public function handle(TelegramService $telegram): int
    {
        $now = Carbon::now(config('quadrang.config.timezone'));

        $sent = $telegram->send(implode("\n", [
            '🟢 <b>Clock-In</b>',
            '🗓 '.$now->translatedFormat('l, d F Y'),
            '🕒 '.$now->format('H:i').' WIB',
            '📍 '.config('quadrang.config.latitude').', '.config('quadrang.config.longitude'),
            '📌 Status: <code>clocked_in</code>',
            '',
            '<i>Sample message — the scheduler is wired up correctly.</i>',
        ]));

        if (! $sent) {
            $this->error('Not delivered. Check storage/logs for the reason from Telegram.');
            $this->line('If it says "chat not found", open a chat with the bot and press Start first.');

            return self::FAILURE;
        }

        $this->info('Sent.');

        return self::SUCCESS;
    }
}
