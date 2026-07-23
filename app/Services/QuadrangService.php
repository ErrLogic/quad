<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class QuadrangService
{
    /**
     * Cache key holding the session captured by the last successful login.
     */
    public const SESSION_CACHE_KEY = 'quadrang.session';

    public const STATE_IN = 'clocked_in';

    public const STATE_OUT = 'clocked_out';

    /**
     * Month names as rendered in the Periode column of the timesheet view.
     */
    public const MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    public string $year;

    public string $month;

    /**
     * @var array{csrf_token: string, session_id: string, cookie: string}|null
     */
    protected ?array $session = null;

    public function __construct(protected HolidayService $holidays)
    {
        $now = Carbon::now();
        $this->year = $now->year;
        $this->month = $now->month;
    }

    /**
     * Log in and cache the resulting csrftoken/sessionid pair for later calls.
     *
     * @return array{csrf_token: string, session_id: string, cookie: string}
     *
     * @throws ConnectionException
     */
    public function login(): array
    {
        $username = config('quadrang.config.username');
        $password = config('quadrang.config.password');

        if (! $username || ! $password) {
            throw new RuntimeException('Quadrang credentials are not configured.');
        }

        $loginUrl = $this->url('/login/?next=/');

        // The login form ships a one-shot csrfmiddlewaretoken bound to the csrftoken cookie.
        $form = Http::get($loginUrl);
        $csrfCookie = $this->cookieFrom($form, 'csrftoken');

        if (! preg_match('#name="csrfmiddlewaretoken"\s+value="([^"]+)"#', $form->body(), $matches)) {
            throw new RuntimeException('Unable to read csrfmiddlewaretoken from the Quadrang login page.');
        }

        $response = Http::asForm()
            ->withoutRedirecting()
            ->withHeaders([
                'Referer' => $loginUrl,
                'Origin' => rtrim(config('quadrang.config.base_url'), '/'),
                'Cookie' => "csrftoken=$csrfCookie;",
            ])->post($loginUrl, [
                'csrfmiddlewaretoken' => $matches[1],
                'username' => $username,
                'password' => $password,
            ]);

        $sessionId = $this->cookieFrom($response, 'sessionid');

        // A failed login re-renders the form with 200; success redirects.
        if ($response->status() !== 302 || ! $sessionId) {
            throw new RuntimeException('Quadrang login failed: check the username and password.');
        }

        $session = [
            'csrf_token' => $this->cookieFrom($response, 'csrftoken') ?: $csrfCookie,
            'session_id' => $sessionId,
            'cookie' => '',
        ];
        $session['cookie'] = "csrftoken={$session['csrf_token']}; sessionid={$session['session_id']};";

        Cache::forever(self::SESSION_CACHE_KEY, $session);
        $this->session = $session;

        return $session;
    }

    /**
     * @throws ConnectionException
     */
    public function createTimeSheet(): bool
    {
        $payload = [
            'id_user' => '',
            'year' => $this->year,
            'month' => $this->month,
        ];

        $response = Http::asForm()
            ->withHeaders($this->authHeaders($this->url('/attendance/timesheet-view')))
            ->post($this->url('/attendance/timesheet-create'), $payload);

        if ($response->failed()) {
            return false;
        }

        // Cloudflare appends a beacon <script> to the response, so the reload
        // marker cannot be compared for equality. A duplicate is re-rendered as
        // the form with an error list and is just as good as a fresh create.
        return str_contains($response->body(), '<script>window.location.reload()</script>')
            || str_contains($response->body(), 'Timesheet untuk bulan dan tahun ini sudah ada.');
    }

    /**
     * Find the task link for the current month in a timesheet-view page.
     *
     * The view ignores the month/year query string and always lists every
     * timesheet, so the row has to be matched on its Periode/Tahun cells.
     */
    public function findCurrentTimeSheetId(string $body): ?string
    {
        $month = self::MONTHS[(int) $this->month] ?? null;

        foreach (explode('oh-sticky-table__tr', $body) as $row) {
            if (! preg_match('#/attendance/task/(\d+)#', $row, $link)) {
                continue;
            }

            preg_match_all('#oh-sticky-table__td[^>]*>\s*([^<]*?)\s*<#', $row, $cells);
            $values = $cells[1];

            if (in_array($month, $values, true) && in_array((string) $this->year, $values, true)) {
                return $link[1];
            }
        }

        return null;
    }

    /**
     * @throws ConnectionException
     */
    public function getCurrentTimeSheet(): Response
    {
        return Http::withHeaders([
            'Cookie' => $this->session()['cookie'],
        ])->get($this->url("/attendance/timesheet-view/?month=$this->month&year=$this->year"));
    }

    /**
     * @throws ConnectionException
     */
    public function createTask(string $timeSheetId, string $task): array
    {
        $year = $this->year;
        $month = $this->month;

        $start = Carbon::createFromDate($year, $month, 1);
        $end = $start->copy()->endOfMonth();

        $period = CarbonPeriod::create($start, $end);

        $basePayload = [
            [
                'name' => 'type_task',
                'contents' => 'Work',
            ],
            [
                'name' => 'id_project',
                'contents' => '40',
            ],
            [
                'name' => 'start_at',
                'contents' => '07:30',
            ],
            [
                'name' => 'end_at',
                'contents' => '16:30',
            ],
            [
                'name' => 'description',
                'contents' => $task,
            ],
            [
                'name' => 'location',
                'contents' => 'On Site',
            ],
            [
                'name' => 'skills',
                'contents' => '80',
            ],
            [
                'name' => 'custom_location',
                'contents' => null,
            ],
        ];

        $existing = $this->taskDays($timeSheetId);
        $daysOff = $this->holidays->daysOff((int) $year, (int) $month);

        $created = [];
        $skipped = [];
        $failed = [];
        $holidays = [];
        $attempted = [];

        foreach ($period as $date) {
            if ($date->isWeekend()) {
                continue;
            }

            if ($holiday = $daysOff[$date->toDateString()] ?? null) {
                $holidays[] = [
                    'date' => $date->toDateString(),
                    'name' => $holiday['name'],
                    'type' => $holiday['type'],
                ];

                continue;
            }

            $day = (int) $date->format('d');

            // Quadrang happily stores a second task for a day it already has,
            // so re-running would double-fill the month.
            if (in_array($day, $existing, true)) {
                $skipped[] = $date->toDateString();

                continue;
            }

            // A fresh payload per day: appending to the shared one would carry
            // every previous day's date parts into the next request.
            $payload = array_merge($basePayload, [
                [
                    'name' => 'date',
                    'contents' => $day,
                ],
                [
                    'name' => 'end_date',
                    'contents' => $day,
                ],
            ]);

            $response = Http::asMultipart()
                ->withHeaders($this->authHeaders($this->url("/attendance/task/$timeSheetId")))
                ->post($this->url("/attendance/task-create/$timeSheetId"), $payload);

            $attempted[$day] = [
                'date' => $date->toDateString(),
                'status' => $response->status(),
                'reason' => $this->errorFrom($response->body()),
            ];
        }

        // task-create answers with the reload marker even for input it discards,
        // so the only trustworthy check is re-reading the task list afterwards.
        $stored = $attempted === [] ? $existing : $this->taskDays($timeSheetId);

        foreach ($attempted as $day => $attempt) {
            if (in_array($day, $stored, true)) {
                $created[] = $attempt['date'];

                continue;
            }

            $failed[] = [
                'date' => $attempt['date'],
                'status' => $attempt['status'],
                'reason' => $attempt['reason'] ?? 'Quadrang accepted the request but stored no task',
            ];
        }

        return [
            'timesheet_id' => $timeSheetId,
            'month' => $month,
            'year' => $year,
            'created' => count($created),
            'skipped' => count($skipped),
            'failed' => count($failed),
            'holidays' => count($holidays),
            'dates' => $created,
            'skipped_dates' => $skipped,
            'failures' => $failed,
            'holiday_dates' => $holidays,
        ];
    }

    /**
     * Days of the month that already carry a task on a timesheet.
     *
     * @return list<int>
     *
     * @throws ConnectionException
     */
    public function taskDays(string $timeSheetId): array
    {
        $response = Http::withHeaders([
            'Cookie' => $this->session()['cookie'],
        ])->get($this->url("/attendance/task/$timeSheetId"));

        return $this->parseTaskDays($response->body());
    }

    /**
     * @return list<int>
     */
    public function parseTaskDays(string $body): array
    {
        $days = [];

        foreach (explode('oh-sticky-table__tr', $body) as $row) {
            // Only real task rows carry a detail modal target.
            if (! str_contains($row, 'detailTimesheet')) {
                continue;
            }

            preg_match_all('#oh-sticky-table__td[^>]*>\s*([^<]*?)\s*<#', $row, $cells);

            // Columns are: No, Date, Start, End, …
            if (isset($cells[1][1]) && is_numeric($cells[1][1])) {
                $days[] = (int) $cells[1][1];
            }
        }

        return array_values(array_unique($days));
    }

    /**
     * Pull the first message out of a re-rendered form's error list.
     */
    protected function errorFrom(string $body): ?string
    {
        if (preg_match('#<ul class="errorlist[^"]*">\s*<li>(.*?)</li>#s', $body, $matches)) {
            return trim(html_entity_decode(strip_tags($matches[1])));
        }

        return null;
    }

    /**
     * Clock in at the configured coordinates.
     *
     * @return array{state: string, changed: bool, latitude: string, longitude: string}
     *
     * @throws ConnectionException
     */
    public function clockIn(): array
    {
        return $this->clock('clock-in', self::STATE_IN);
    }

    /**
     * Clock out at the configured coordinates.
     *
     * @return array{state: string, changed: bool, latitude: string, longitude: string}
     *
     * @throws ConnectionException
     */
    public function clockOut(): array
    {
        return $this->clock('clock-out', self::STATE_OUT);
    }

    /**
     * Whether the employee is currently clocked in, read from the profile page.
     *
     * @throws ConnectionException
     */
    public function attendanceState(): ?string
    {
        $response = Http::withHeaders([
            'Cookie' => $this->session()['cookie'],
        ])->get($this->url('/employee/employee-profile/'));

        return $this->parseAttendanceState($response->body());
    }

    /**
     * The clock widget renders the action still available, so a page offering
     * "Clock-Out" means the employee is currently clocked in.
     */
    public function parseAttendanceState(string $body): ?string
    {
        if (! preg_match('#hr-Check-In-out-text[^>]*>\s*(Clock-In|Clock-Out)\s*<#', $body, $matches)) {
            return null;
        }

        return $matches[1] === 'Clock-Out' ? self::STATE_IN : self::STATE_OUT;
    }

    /**
     * @return array{state: string, changed: bool, latitude: string, longitude: string}
     *
     * @throws ConnectionException
     */
    protected function clock(string $action, string $target): array
    {
        $latitude = (string) config('quadrang.config.latitude');
        $longitude = (string) config('quadrang.config.longitude');

        if ($latitude === '' || $longitude === '') {
            throw new RuntimeException('Quadrang coordinates are not configured.');
        }

        $today = Carbon::now();

        if ($holiday = $this->holidays->forDate($today)) {
            throw new RuntimeException(
                "{$today->toDateString()} is {$holiday['name']} ({$holiday['type']}) — not a working day."
            );
        }

        if ($today->isWeekend()) {
            throw new RuntimeException("{$today->toDateString()} is a weekend — not a working day.");
        }

        // Clocking in twice is not a no-op upstream, so check the current state
        // rather than firing blindly.
        if ($this->attendanceState() === $target) {
            return [
                'state' => $target,
                'changed' => false,
                'latitude' => $latitude,
                'longitude' => $longitude,
            ];
        }

        $response = Http::withHeaders([
            'Cookie' => $this->session()['cookie'],
            'Referer' => $this->url('/employee/employee-profile/'),
        ])->get($this->url("/attendance/$action?lat=$latitude&lon=$longitude"));

        // The endpoint answers with the re-rendered clock widget, so the
        // response itself reports the resulting state.
        $state = $this->parseAttendanceState($response->body()) ?? $this->attendanceState();

        if ($state !== $target) {
            throw new RuntimeException("Quadrang did not register the $action.");
        }

        return [
            'state' => $state,
            'changed' => true,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    /**
     * The cached session, logging in on demand when there is none.
     *
     * @return array{csrf_token: string, session_id: string, cookie: string}
     *
     * @throws ConnectionException
     */
    public function session(): array
    {
        if ($this->session !== null) {
            return $this->session;
        }

        $cached = Cache::get(self::SESSION_CACHE_KEY);

        if ($cached && $this->sessionIsValid($cached)) {
            return $this->session = $cached;
        }

        return $this->login();
    }

    /**
     * Quadrang serves expired sessions a normal 200 instead of redirecting to
     * the login page, so a stale cookie is otherwise indistinguishable from an
     * empty timesheet. The login page itself is the one reliable tell: it
     * redirects when the session is live and renders when it is not.
     *
     * @param  array{cookie: string}  $session
     *
     * @throws ConnectionException
     */
    public function sessionIsValid(array $session): bool
    {
        $response = Http::withoutRedirecting()
            ->withHeaders(['Cookie' => $session['cookie']])
            ->get($this->url('/login/?next=/'));

        return $response->status() === 302;
    }

    public function forgetSession(): void
    {
        Cache::forget(self::SESSION_CACHE_KEY);
        $this->session = null;
    }

    /**
     * @throws ConnectionException
     */
    protected function authHeaders(string $referer): array
    {
        $session = $this->session();

        return [
            'X-CSRFToken' => $session['csrf_token'],
            'Referer' => $referer,
            'Cookie' => $session['cookie'],
        ];
    }

    protected function url(string $path): string
    {
        return rtrim(config('quadrang.config.base_url'), '/').$path;
    }

    protected function cookieFrom(Response $response, string $name): ?string
    {
        foreach ($response->cookies()->toArray() as $cookie) {
            if ($cookie['Name'] === $name) {
                return $cookie['Value'];
            }
        }

        return null;
    }
}
