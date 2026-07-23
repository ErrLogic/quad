<?php

namespace Tests\Feature;

use App\Services\QuadrangService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class HolidaySkippingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * March 2026 carries the Idul Fitri and Nyepi cluster: the 18th to the
     * 24th, of which the 21st and 22nd fall on a weekend anyway.
     */
    private const HOLIDAYS = [
        ['date' => '2026-03-18', 'name' => 'Nyepi Joint Holiday', 'type' => 'Joint Holiday'],
        ['date' => '2026-03-19', 'name' => 'Nyepi', 'type' => 'Public Holiday'],
        ['date' => '2026-03-20', 'name' => 'Idul Fitri Joint Holiday', 'type' => 'Joint Holiday'],
        ['date' => '2026-03-21', 'name' => 'Idul Fitri', 'type' => 'Public Holiday'],
        ['date' => '2026-03-21', 'name' => 'Hari Down Syndrome Sedunia', 'type' => 'Observance'],
        ['date' => '2026-03-23', 'name' => 'Idul Fitri Joint Holiday', 'type' => 'Joint Holiday'],
        ['date' => '2026-03-24', 'name' => 'Idul Fitri Joint Holiday', 'type' => 'Joint Holiday'],
        ['date' => '2026-03-30', 'name' => 'Hari Film Nasional', 'type' => 'Observance'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-03-10 09:00:00');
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

    public function test_it_skips_holidays_and_weekends_when_filling_a_month(): void
    {
        $expected = $this->workingDays();

        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => self::HOLIDAYS]),
            '*/login/*' => Http::response('', 302),
            '*/attendance/task-create/*' => Http::response('<script>window.location.reload()</script>'),
            '*/attendance/task/9' => Http::sequence()
                ->push($this->taskPage([]))
                ->push($this->taskPage($expected)),
        ]);

        $result = app(QuadrangService::class)->createTask('9', 'Work');

        $this->assertSame(count($expected), $result['created']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame(5, $result['holidays']);
        $this->assertSame(
            ['2026-03-18', '2026-03-19', '2026-03-20', '2026-03-23', '2026-03-24'],
            array_column($result['holiday_dates'], 'date'),
        );

        // The observance on the 30th is a working day and must still be filled.
        $this->assertContains('2026-03-30', $result['dates']);

        $posted = [];
        Http::recorded(function ($request) use (&$posted) {
            if (str_contains($request->url(), 'task-create')) {
                $posted[] = $this->dayOf($request->body());
            }
        });

        $this->assertSame($expected, $posted);
        $this->assertNotContains(19, $posted);
    }

    public function test_it_refuses_to_clock_in_on_a_holiday(): void
    {
        Carbon::setTestNow('2026-03-19 09:00:00');

        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => self::HOLIDAYS]),
            '*/login/*' => Http::response('', 302),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('2026-03-19 is Nyepi (Public Holiday)');

        app(QuadrangService::class)->clockIn();
    }

    public function test_it_refuses_to_clock_in_at_the_weekend(): void
    {
        Carbon::setTestNow('2026-03-14 09:00:00');

        Http::fake([
            '*use.api.co.id*' => Http::response(['is_success' => true, 'data' => self::HOLIDAYS]),
            '*/login/*' => Http::response('', 302),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is a weekend');

        app(QuadrangService::class)->clockIn();
    }

    /**
     * @return list<int>
     */
    private function workingDays(): array
    {
        $off = ['2026-03-18', '2026-03-19', '2026-03-20', '2026-03-23', '2026-03-24'];
        $days = [];

        foreach (Carbon::parse('2026-03-01')->daysUntil('2026-03-31') as $date) {
            if (! $date->isWeekend() && ! in_array($date->toDateString(), $off, true)) {
                $days[] = (int) $date->format('d');
            }
        }

        return $days;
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

    private function dayOf(string $body): int
    {
        preg_match('#name="date"\r?\n?.*?\r?\n\r?\n(\d+)#s', $body, $matches);

        return (int) ($matches[1] ?? 0);
    }
}
