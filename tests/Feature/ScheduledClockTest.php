<?php

namespace Tests\Feature;

use App\Services\QuadrangService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
