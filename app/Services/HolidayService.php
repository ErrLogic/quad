<?php

namespace App\Services;

use App\Models\Holiday;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Indonesian public holidays, from api.co.id's SKB-derived calendar.
 *
 * The calendar is stored in the holidays table a whole year at a time, so the
 * API is touched once per year on demand plus once a month by holidays:sync.
 * Everything else reads the database.
 */
class HolidayService
{
    /**
     * Years already loaded in this process, keyed by year.
     *
     * @var array<int, array<string, array{name: string, type: string}>>
     */
    protected array $loaded = [];

    /**
     * Days off in a month, keyed by Y-m-d.
     *
     * @return array<string, array{name: string, type: string}>
     *
     * @throws ConnectionException
     */
    public function daysOff(int $year, int $month): array
    {
        $prefix = sprintf('%04d-%02d', $year, $month);

        return array_filter(
            $this->year($year),
            fn (string $date) => str_starts_with($date, $prefix),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The day off falling on a date, or null when it is a working day.
     *
     * @return array{name: string, type: string}|null
     *
     * @throws ConnectionException
     */
    public function forDate(CarbonInterface $date): ?array
    {
        return $this->year((int) $date->year)[$date->toDateString()] ?? null;
    }

    /**
     * Every day off in a year, fetching the calendar only when the database
     * has nothing for it.
     *
     * @return array<string, array{name: string, type: string}>
     *
     * @throws ConnectionException
     */
    public function year(int $year): array
    {
        if (isset($this->loaded[$year])) {
            return $this->loaded[$year];
        }

        if (! Holiday::query()->forYear($year)->exists()) {
            // A year the API has no data for yet (it currently stops at the
            // current year) would otherwise be re-fetched on every lookup.
            Cache::remember("holidays.synced.$year", now()->addHours(6), function () use ($year) {
                $count = $this->sync($year);

                if ($count === 0) {
                    Log::warning("The holiday calendar has no entries for $year.");
                }

                return true;
            });
        }

        return $this->loaded[$year] = Holiday::query()
            ->forYear($year)
            ->daysOff()
            ->orderBy('date')
            ->get()
            ->mapWithKeys(fn (Holiday $holiday) => [
                $holiday->date->toDateString() => [
                    'name' => $holiday->name,
                    'type' => $holiday->type,
                ],
            ])
            ->all();
    }

    /**
     * Pull a year from the API and upsert it. Returns the row count written.
     *
     * @throws ConnectionException
     */
    public function sync(int $year): int
    {
        $rows = [];
        $now = now();

        foreach ($this->fetch($year) as $holiday) {
            $rows[] = [
                'date' => $holiday['date'],
                'name' => $holiday['name'],
                'type' => $holiday['type'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        if ($rows !== []) {
            // Tentative lunar dates move when the SKB is confirmed, so an
            // existing row is updated rather than left stale.
            Holiday::query()->upsert($rows, ['date', 'name'], ['type', 'updated_at']);
        }

        unset($this->loaded[$year]);

        return count($rows);
    }

    /**
     * @return list<array{date: string, name: string, type: string}>
     *
     * @throws ConnectionException
     */
    protected function fetch(int $year): array
    {
        $key = (string) config('holidays.key');

        if ($key === '') {
            throw new RuntimeException('Holiday API key is not configured.');
        }

        $holidays = [];
        $page = 1;

        do {
            $response = Http::withHeaders(['x-api-co-id' => $key])
                ->get(rtrim(config('holidays.base_url'), '/').'/holidays/indonesia/', [
                    'year' => $year,
                    'page' => $page,
                ]);

            if ($response->failed() || $response->json('is_success') !== true) {
                throw new RuntimeException(
                    'Could not read the holiday calendar: '.($response->json('message') ?? "HTTP {$response->status()}")
                );
            }

            foreach ($response->json('data') ?? [] as $holiday) {
                $holidays[] = [
                    'date' => $holiday['date'],
                    'name' => $holiday['name'],
                    'type' => $holiday['type'],
                ];
            }

            $totalPages = (int) ($response->json('paging.total_page') ?? 1);
        } while (++$page <= $totalPages);

        return $holidays;
    }
}
