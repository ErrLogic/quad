<?php

namespace Tests\Feature;

use App\Services\QuadrangService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduledClockTest extends TestCase
{
    use RefreshDatabase;

    private const HOLIDAYS = [
        ['date' => '2026-08-17', 'name' => 'Indonesian Independence Day', 'type' => 'Public Holiday'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('telegram.bot_token', 'test-token');
        config()->set('telegram.chat_id', '123');

        Cache::forever(QuadrangService::SESSION_CACHE_KEY, [
            'csrf_token' => 'token',
            'session_id' => 'session',
            'cookie' => 'csrftoken=token; sessionid=session;',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function fake(array $extra = []): void
    {
        Http::fake(array_merge([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => self::HOLIDAYS]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
            '*/login/*' => Http::response('', 302),
        ], $extra));
    }

    private function widget(string $offering): string
    {
        return "<div><span class=\"hr-Check-In-out-text\" style=\"display: none;\">$offering</span></div>";
    }

    public function test_it_clocks_in_and_reports_to_telegram(): void
    {
        // A Tuesday, past the end of the window so the random minute has passed.
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:29:00', 'Asia/Jakarta'));

        $this->fake([
            '*/employee/employee-profile/*' => Http::response($this->widget('Clock-In')),
            '*/attendance/clock-in*' => Http::response($this->widget('Clock-Out')),
        ]);

        $this->artisan('attendance:clock in --window=07:00-07:29')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/attendance/clock-in?lat='));

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'api.telegram.org')
                && str_contains($request['text'], 'Clock-In')
                && str_contains($request['text'], '07:29 WIB')
                && str_contains($request['text'], 'clocked_in')
                && $request['parse_mode'] === 'HTML'
                && $request['chat_id'] === '123';
        });
    }

    public function test_it_fires_inside_the_drawn_minute_instead_of_the_next_one(): void
    {
        // The exact draw that was silently lost on 2026-08-31: a time in the
        // closing minute of the window. Deferring it to 07:29 meant deferring
        // it past the last run the scheduler makes.
        Carbon::setTestNow(Carbon::parse('2026-08-31 07:28:00', 'Asia/Jakarta'));
        Cache::forever('attendance:in:target:2026-08-31', '07:28:16');

        $this->fake([
            '*/employee/employee-profile/*' => Http::response($this->widget('Clock-In')),
            '*/attendance/clock-in*' => Http::response($this->widget('Clock-Out')),
        ]);

        // No --sleep: the option only decides whether to wait out the seconds.
        $this->artisan('attendance:clock in --window=07:00-07:29')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/attendance/clock-in?lat='));
    }

    public function test_it_still_waits_through_the_minute_before_the_drawn_one(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-31 07:27:59', 'Asia/Jakarta'));
        Cache::forever('attendance:in:target:2026-08-31', '07:28:16');

        $this->fake();

        $this->artisan('attendance:clock in --window=07:00-07:29')
            ->expectsOutputToContain('Waiting for 07:28:16 WIB')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    /**
     * The scheduler has to keep firing through the closing minute of the window
     * the command draws from, or a draw landing in it never gets a run at all.
     *
     * @return array<string, array{string, string}>
     */
    public static function windowEdges(): array
    {
        return [
            'clock-in opens' => ['in', '07:00:00'],
            'clock-in closes' => ['in', '07:29:00'],
            'clock-out opens' => ['out', '16:35:00'],
            'clock-out closes' => ['out', '17:30:00'],
        ];
    }

    #[DataProvider('windowEdges')]
    public function test_the_scheduler_covers_every_minute_of_the_draw_window(string $action, string $time): void
    {
        // UTC on purpose: the interval has to come from QUADRANG_TIMEZONE, not
        // from whatever the application timezone happens to be.
        $default = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            Carbon::setTestNow(Carbon::parse("2026-08-31 $time", 'Asia/Jakarta'));

            $event = $this->scheduledClock($action);

            $this->assertTrue($event->isDue($this->app), "$action is not due at $time WIB.");
            $this->assertTrue($event->filtersPass($this->app), "$action is filtered out at $time WIB.");
        } finally {
            date_default_timezone_set($default);
        }
    }

    /**
     * Load routes/console.php against a fresh Schedule, so the event is built
     * at the frozen time — between() resolves its interval when it is called.
     */
    private function scheduledClock(string $action): Event
    {
        $this->app->instance(Schedule::class, new Schedule);
        Facade::clearResolvedInstance(Schedule::class);

        require base_path('routes/console.php');

        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (str_contains($event->command ?? '', "attendance:clock $action")) {
                return $event;
            }
        }

        $this->fail("No scheduled attendance:clock $action command.");
    }

    public function test_it_does_nothing_before_the_random_minute(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:00:00', 'Asia/Jakarta'));
        // Force the draw to land at the end of the window.
        Cache::forever('attendance:in:target:2026-08-18', '07:29:00');

        $this->fake();

        $this->artisan('attendance:clock in --window=07:00-07:29')
            ->expectsOutputToContain('Waiting for 07:29:00 WIB')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_it_skips_holidays_without_notifying(): void
    {
        // End of the window, so the drawn minute has certainly passed.
        Carbon::setTestNow(Carbon::parse('2026-08-17 07:29:00', 'Asia/Jakarta'));

        $this->fake();

        $this->artisan('attendance:clock in --window=07:00-07:29')
            ->expectsOutputToContain('Not a working day')
            ->assertSuccessful();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'api.telegram.org'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'quadrang'));
    }

    public function test_it_runs_once_per_day(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:29:00', 'Asia/Jakarta'));

        $this->fake([
            '*/employee/employee-profile/*' => Http::response($this->widget('Clock-In')),
            '*/attendance/clock-in*' => Http::response($this->widget('Clock-Out')),
        ]);

        $this->artisan('attendance:clock in --window=07:00-07:29')->assertSuccessful();
        $telegramCalls = collect(Http::recorded())->filter(
            fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org')
        )->count();

        // The scheduler fires again the next minute.
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:30:00', 'Asia/Jakarta'));
        $this->artisan('attendance:clock in --window=07:00-07:29')
            ->expectsOutputToContain('Already handled')
            ->assertSuccessful();

        $this->assertSame(1, $telegramCalls);
        $this->assertSame(
            1,
            collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))->count(),
        );
    }

    public function test_it_alerts_once_when_clocking_in_fails(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:29:00', 'Asia/Jakarta'));

        $this->fake([
            '*/employee/employee-profile/*' => Http::response($this->widget('Clock-In')),
            // Quadrang accepts the request but the widget never flips.
            '*/attendance/clock-in*' => Http::response($this->widget('Clock-In')),
        ]);

        $this->artisan('attendance:clock in --window=07:00-07:29')->assertFailed();
        $this->artisan('attendance:clock in --window=07:00-07:29')->assertFailed();

        $alerts = collect(Http::recorded())
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.telegram.org'))
            ->filter(fn ($pair) => str_contains($pair[0]['text'], 'failed'));

        $this->assertCount(1, $alerts, 'The failure should be alerted once, not every minute.');
    }

    public function test_clock_out_uses_its_own_window_and_flag(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 17:30:00', 'Asia/Jakarta'));

        $this->fake([
            '*/employee/employee-profile/*' => Http::response($this->widget('Clock-Out')),
            '*/attendance/clock-out*' => Http::response($this->widget('Clock-In')),
        ]);

        $this->artisan('attendance:clock out --window=16:35-17:30')->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/attendance/clock-out?lat='));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request['text'], 'Clock-Out')
            && str_contains($request['text'], 'clocked_out'));
    }

    public function test_the_random_time_stays_inside_the_window_and_varies(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 07:00:00', 'Asia/Jakarta'));
        $this->fake();

        $drawn = [];

        for ($i = 0; $i < 60; $i++) {
            Cache::forget('attendance:in:target:2026-08-18');
            $this->artisan('attendance:clock in --window=07:00-07:29');

            $target = Carbon::parse('2026-08-18 '.Cache::get('attendance:in:target:2026-08-18'), 'Asia/Jakarta');

            $this->assertTrue(
                $target->betweenIncluded(
                    Carbon::parse('2026-08-18 07:00:00', 'Asia/Jakarta'),
                    Carbon::parse('2026-08-18 07:29:00', 'Asia/Jakarta'),
                ),
                "Drawn time {$target->format('H:i:s')} fell outside 07:00-07:29.",
            );

            $drawn[] = $target->format('H:i:s');
        }

        // Not a distribution test, just proof the time is not a fixed value.
        $this->assertGreaterThan(30, count(array_unique($drawn)));
    }

    public function test_clock_out_draws_from_its_own_window(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-18 16:35:00', 'Asia/Jakarta'));
        $this->fake();

        for ($i = 0; $i < 20; $i++) {
            Cache::forget('attendance:out:target:2026-08-18');
            $this->artisan('attendance:clock out --window=16:35-17:30');

            $target = Carbon::parse('2026-08-18 '.Cache::get('attendance:out:target:2026-08-18'), 'Asia/Jakarta');

            $this->assertTrue($target->betweenIncluded(
                Carbon::parse('2026-08-18 16:35:00', 'Asia/Jakarta'),
                Carbon::parse('2026-08-18 17:30:00', 'Asia/Jakarta'),
            ), "Drawn time {$target->format('H:i:s')} fell outside 16:35-17:30.");
        }
    }
}
