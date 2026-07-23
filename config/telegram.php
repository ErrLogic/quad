<?php

return [
    'bot_token' => env('TELEGRAM_BOT_TOKEN', ''),

    'chat_id' => env('TELEGRAM_CHAT_ID', ''),

    /*
     * Every scheduled run reports here. Set to false to silence the bot
     * without unscheduling the commands.
     */
    'enabled' => (bool) env('TELEGRAM_ENABLED', true),
];
