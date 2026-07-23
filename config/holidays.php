<?php

return [
    'base_url' => env('HOLIDAY_API_BASE_URL', 'https://use.api.co.id'),

    'key' => env('HOLIDAY_API_KEY', ''),

    /*
     * Types that mean nobody is at work. "Observance" is deliberately absent:
     * Hari Kartini, Hari Batik and friends are ordinary working days.
     */
    'day_off_types' => [
        'Public Holiday',
        'Joint Holiday',
        'National Holiday',
    ],

    /*
     * Holidays for a past or current month barely move, so cache hard enough
     * that an outage upstream cannot block a month that was already fetched.
     */
    'cache_ttl' => (int) env('HOLIDAY_CACHE_TTL', 60 * 60 * 24 * 30),
];
