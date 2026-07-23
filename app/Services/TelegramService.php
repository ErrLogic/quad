<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    /**
     * Send a report. Never throws: a scheduled clock-in must not be considered
     * failed just because the notification could not be delivered.
     */
    public function send(string $message): bool
    {
        $token = (string) config('telegram.bot_token');
        $chatId = (string) config('telegram.chat_id');

        if (! config('telegram.enabled') || $token === '' || $chatId === '') {
            return false;
        }

        try {
            $response = Http::post("https://api.telegram.org/bot$token/sendMessage", [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Telegram notification failed: '.$e->getMessage());

            return false;
        }

        if ($response->failed()) {
            Log::warning('Telegram notification rejected: '.$response->body());

            return false;
        }

        return true;
    }

    /**
     * Escape the three characters Telegram's HTML parse mode cares about.
     */
    public function escape(string $value): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $value);
    }
}
