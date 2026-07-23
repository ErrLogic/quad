<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Services\HolidayService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HolidayStorageTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = [
        ['date' => '2026-01-01', 'name' => "New Year's Day", 'type' => 'Public Holiday'],
        ['date' => '2026-03-21', 'name' => 'Idul Fitri (Tentative Date)', 'type' => 'Public Holiday'],
        ['date' => '2026-03-21', 'name' => 'Hari Down Syndrome Sedunia', 'type' => 'Observance'],
        ['date' => '2026-03-23', 'name' => 'Idul Fitri Joint Holiday', 'type' => 'Joint Holiday'],
        ['date' => '2026-06-01', 'name' => 'Pancasila Day', 'type' => 'National Holiday'],
        ['date' => '2026-04-21', 'name' => 'Hari Kartini', 'type' => 'Observance'],
    ];

    private function fake(): void
    {
        Http::fake([
            '*use.api.co.id*' => Http::response([
                'is_success' => true,
                'data' => self::PAYLOAD,
                'paging' => ['page' => 1, 'size' => 100, 'total_item' => 6, 'total_page' => 1],
            ]),
        ]);
    }

    public function test_a_year_is_fetched_once_no_matter_how_many_lookups(): void
    {
        $this->fake();

        $service = app(HolidayService::class);

        $service->daysOff(2026, 1);
        $service->daysOff(2026, 3);
        $service->daysOff(2026, 6);
        $service->forDate(Carbon::parse('2026-04-21'));

        Http::assertSentCount(1);

        // A fresh instance reads the database, still without calling the API.
        app(HolidayService::class)->daysOff(2026, 3);
        Http::assertSentCount(1);
    }

    public function test_it_stores_every_type_but_only_reports_days_off(): void
    {
        $this->fake();

        app(HolidayService::class)->sync(2026);

        $this->assertDatabaseCount('holidays', 6);
        $this->assertDatabaseHas('holidays', ['name' => 'Hari Kartini', 'type' => 'Observance']);

        $march = app(HolidayService::class)->daysOff(2026, 3);

        $this->assertSame(['2026-03-21', '2026-03-23'], array_keys($march));
        $this->assertSame('Idul Fitri (Tentative Date)', $march['2026-03-21']['name']);

        // Kartini is stored but is a working day.
        $this->assertNull(app(HolidayService::class)->forDate(Carbon::parse('2026-04-21')));
    }

    public function test_syncing_updates_a_tentative_date_without_duplicating_it(): void
    {
        // One fake with two responses: re-declaring Http::fake() would leave
        // the first stub matching, since the earliest match wins.
        Http::fake([
            '*use.api.co.id*' => Http::sequence()
                ->push(['is_success' => true, 'data' => self::PAYLOAD, 'paging' => ['total_page' => 1]])
                // The type is corrected upstream on the next sync.
                ->push(['is_success' => true, 'data' => [
                    ['date' => '2026-03-21', 'name' => 'Idul Fitri (Tentative Date)', 'type' => 'Joint Holiday'],
                ], 'paging' => ['total_page' => 1]]),
        ]);

        app(HolidayService::class)->sync(2026);
        app(HolidayService::class)->sync(2026);

        $this->assertSame(1, Holiday::query()->where('date', '2026-03-21')->where('name', 'like', 'Idul Fitri%')->count());
        $this->assertDatabaseHas('holidays', ['date' => '2026-03-21', 'type' => 'Joint Holiday']);
    }

    public function test_it_follows_pagination(): void
    {
        Http::fake([
            '*use.api.co.id*' => Http::sequence()
                ->push(['is_success' => true, 'data' => [self::PAYLOAD[0]], 'paging' => ['total_page' => 2]])
                ->push(['is_success' => true, 'data' => [self::PAYLOAD[3]], 'paging' => ['total_page' => 2]]),
        ]);

        $this->assertSame(2, app(HolidayService::class)->sync(2026));
        Http::assertSentCount(2);
    }

    public function test_the_sync_command_covers_this_year_and_the_next(): void
    {
        $this->fake();

        $this->artisan('holidays:sync')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'year='.now()->year));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'year='.(now()->year + 1)));
    }
}
