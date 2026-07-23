<?php

namespace Tests\Feature;

use App\Services\QuadrangService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ScheduledTimeSheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('telegram.bot_token', 'test-token');
        config()->set('telegram.chat_id', '123');

        // The 20th, the day the schedule fires.
        Carbon::setTestNow(Carbon::parse('2026-08-20 08:00:00', 'Asia/Jakarta'));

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

    public function test_it_fills_the_month_and_reports_the_breakdown(): void
    {
        $days = [];

        foreach (Carbon::parse('2026-08-01')->daysUntil('2026-08-31') as $date) {
            if (! $date->isWeekend() && $date->toDateString() !== '2026-08-17') {
                $days[] = (int) $date->format('d');
            }
        }

        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => [
                ['date' => '2026-08-17', 'name' => 'Indonesian Independence Day', 'type' => 'Public Holiday'],
            ]]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
            '*/login/*' => Http::response('', 302),
            '*/attendance/timesheet-create*' => Http::response('<script>window.location.reload()</script>'),
            '*/attendance/timesheet-view*' => Http::response($this->timeSheetPage()),
            '*/attendance/task-create/*' => Http::response('<script>window.location.reload()</script>'),
            '*/attendance/task/77' => Http::sequence()
                ->push($this->taskPage([]))
                ->push($this->taskPage($days)),
        ]);

        $this->artisan('timesheet:fill')->assertSuccessful();

        Http::assertSent(function ($request) use ($days) {
            if (! str_contains($request->url(), 'api.telegram.org')) {
                return false;
            }

            $text = $request['text'];

            return str_contains($text, 'Timesheet filled')
                && str_contains($text, 'August 2026')
                && str_contains($text, '#77')
                && str_contains($text, 'Created: <b>'.count($days).'</b>')
                && str_contains($text, 'Holidays skipped: 1')
                && str_contains($text, '2026-08-17 — Indonesian Independence Day')
                && str_contains($text, 'Failed: 0');
        });
    }

    public function test_it_reports_a_failure_instead_of_staying_silent(): void
    {
        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => []]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
            '*/login/*' => Http::response('', 302),
            '*/attendance/timesheet-create*' => Http::response('<script>window.location.reload()</script>'),
            // The month's row is missing from the listing.
            '*/attendance/timesheet-view*' => Http::response('<html><body>no rows</body></html>'),
        ]);

        $this->artisan('timesheet:fill')->assertFailed();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request['text'], 'Timesheet failed')
            && str_contains($request['text'], 'not found'));
    }

    public function test_the_task_description_is_escaped_for_telegram(): void
    {
        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => []]),
            '*api.telegram.org*' => Http::response(['ok' => true]),
            '*/login/*' => Http::response('', 302),
            '*/attendance/timesheet-create*' => Http::response('<script>window.location.reload()</script>'),
            '*/attendance/timesheet-view*' => Http::response($this->timeSheetPage()),
            '*/attendance/task-create/*' => Http::response('<script>window.location.reload()</script>'),
            '*/attendance/task/77' => Http::response($this->taskPage([])),
        ]);

        // Every day comes back unconfirmed, so this also exercises the
        // partially-filled report.
        $this->artisan('timesheet:fill', ['--task' => 'Fixing A & B <urgent>'])->assertFailed();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.telegram.org')
            && str_contains($request['text'], 'Fixing A &amp; B &lt;urgent&gt;'));
    }

    private function timeSheetPage(): string
    {
        return '<div class="oh-sticky-table__tr">'
            .'<div class="oh-sticky-table__td">Agustus</div>'
            .'<div class="oh-sticky-table__td">2026</div>'
            .'<a href="/attendance/task/77">view</a></div>';
    }

    /**
     * @param  list<int>  $days
     */
    private function taskPage(array $days): string
    {
        $rows = '';

        foreach ($days as $day) {
            $rows .= '<div class="oh-sticky-table__tr">'
                .'<div class="oh-sticky-table__td">1</div>'
                ."<div class=\"oh-sticky-table__td\">$day</div>"
                .'<a data-target="#detailTimesheet1">view</a></div>';
        }

        return "<html><body>$rows</body></html>";
    }
}
