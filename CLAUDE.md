# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A stock Laravel 12 skeleton (PHP 8.2+, SQLite, Vite + Tailwind 4) whose only real feature is an automation client for **Quadrang** (`https://quadrang.steradian.co.id`), a third-party attendance/timesheet web app. The app has no UI of its own beyond Laravel's welcome page — it exists to fill in a month of timesheet entries with one HTTP call.

`README.md` is the untouched Laravel default and carries no project-specific information.

## Commands

```bash
composer dev          # server + queue listener + pail logs + vite, all concurrently
composer test         # clears config, then `artisan test`
php artisan test --filter=ExampleTest   # single test / single method
vendor/bin/pint       # format (Laravel Pint; run before committing PHP)
npm run build         # production asset build
php artisan migrate
```

Tests are PHPUnit (not Pest), split into `tests/Unit` and `tests/Feature`. `phpunit.xml` forces an in-memory SQLite database and array cache/mail/queue drivers, so tests never touch `database/database.sqlite`.

## Architecture

Every route in `routes/api.php` funnels into `QuadrangService`, which owns all Quadrang I/O:

| route | controller | what it drives |
| --- | --- | --- |
| `POST /api/timesheet/create` | `TimeSheetController::create` | timesheet header + a full month of tasks |
| `POST /api/attendance/clock-in` / `clock-out` | `AttendanceController` | the attendance clock widget |
| `GET /api/attendance/status` | `AttendanceController::status` | read-only clock state |
| `POST /api/login` | `AuthController::login` | forces a session refresh (never required — see below) |

### Timesheet flow

`QuadrangService` (`app/Services/QuadrangService.php`) drives three Quadrang endpoints, in order:

0. `POST /login/?next=/` — `login()` scrapes the `csrfmiddlewaretoken` from the login form, posts the env credentials, and caches the resulting `csrftoken`/`sessionid` under `quadrang.session`. Every other call pulls its headers from that cache and logs in on demand.
1. `POST /attendance/timesheet-create` — creates the timesheet for the current year/month. There is no JSON API on the far side; success is a body *containing* `<script>window.location.reload()</script>` (Cloudflare appends a beacon script, so it is never an exact match), and a duplicate is the form re-rendered with `Timesheet untuk bulan dan tahun ini sudah ada.`
2. `GET /attendance/timesheet-view/` — returns HTML listing **every** timesheet; the `month`/`year` query string is ignored by the server. `findCurrentTimeSheetId()` matches the row on its Periode/Tahun cells (Indonesian month names). Do not take the first `href="/attendance/task/N"` on the page — that is the newest month, not necessarily the current one.
3. `POST /attendance/task-create/{timeSheetId}` — one multipart request **per weekday** of the month (weekends skipped via `CarbonPeriod` + `isWeekend()`), each with a fixed 07:30–16:30 "Work"/"On Site" payload. This endpoint returns the reload marker **even for input it silently discards**, so the response body proves nothing; `createTask()` re-reads the task list afterwards and treats a day as created only if it actually appears there.

Consequences to keep in mind when changing this code:

- The integration is **HTML scraping plus session replay**, not an API. Any markup change upstream breaks step 2 silently (empty `$ids` → 404 response).
- Quadrang serves an expired session a normal `200` with an empty-looking page — no redirect, no login form — so a stale cookie is indistinguishable from an empty timesheet by content alone. `sessionIsValid()` probes `/login/?next=/` instead: `302` means live, `200` means dead. `session()` runs that check once per instance and re-logs-in when it fails, so callers never handle expiry.
- The year/month are fixed in the service constructor from `Carbon::now()` — the endpoint can only ever write the *current* month.
- `id_project` (`40`), `skills` (`80`), and `id_user` (empty string) are hard-coded magic values tied to one Quadrang account.
- Quadrang stores a second task for a day that already has one, so `createTask()` skips days already present. Removing that guard makes re-runs double-fill the month.

### Holidays

`HolidayService` (`app/Services/HolidayService.php`) owns the Indonesian calendar and is consulted by both flows: `createTask()` skips holidays alongside weekends, and clocking in/out is refused on a holiday or weekend.

**The API is not the read path — the `holidays` table is.** A whole year is fetched in one paginated pass (`GET https://use.api.co.id/holidays/indonesia/?year=&page=`, `x-api-co-id` header) and upserted; every lookup afterwards is a database query, memoised per instance in `$loaded`. In steady state the scheduler makes **zero** holiday API calls per day — only `holidays:sync` on the 1st of the month touches it.

- The API returns four `type` values. Only `Public Holiday`, `Joint Holiday` (cuti bersama) and `National Holiday` are days off — **`Observance` is not**. Hari Kartini, Hari Batik and Hari Ibu come back as observances and are ordinary working days; treating them as holidays would punch holes in the timesheet. Every type is stored; the `daysOff` scope filters on read, so changing `holidays.day_off_types` needs no re-sync.
- A single date can appear twice, once as a holiday and once as an observance (e.g. `2026-03-21`). The unique key is `(date, name)` so both rows coexist, and the scope picks the right one.
- `sync()` upserts rather than inserts: the lunar holidays are published as `(Tentative Date)` and shift when the SKB is confirmed, so the monthly re-sync corrects dates already stored.
- A year with no rows is fetched on demand, guarded by a 6-hour `holidays.synced.{year}` cache flag — otherwise a year the API does not carry yet (its data currently stops at the current year) would be re-fetched on every single lookup.

### Attendance flow

`GET /attendance/clock-in?lat=&lon=` (and `clock-out`) are plain GETs — no CSRF token, no form — that return the re-rendered clock widget rather than JSON or a status. `parseAttendanceState()` reads the button label out of that fragment: a widget offering **Clock-Out** means the employee is currently clocked *in*. The service checks the state before acting (clocking in twice is not a no-op upstream) and re-checks after, so `changed: false` means the account was already in the target state and no request was sent.

## Docker

```bash
docker compose up -d --build
docker compose logs -f app
docker compose exec app supervisorctl status
docker compose exec app php artisan telegram:test
```

**One service, one container**: nginx + php-fpm + `schedule:work`, all supervised. Built in three stages (`assets` → `vendor` → `runtime`) so neither node nor composer ends up in the shipped image.

- supervisord runs as root — that is what lets the nginx and php-fpm masters drop their workers to `app` (uid 1000) and what lets `entrypoint` chown freshly created volumes. Every artisan call in the entrypoint goes through `su-exec app`, so nothing under `storage/` ends up root-owned and unwritable by the workers.
- Programs live in `docker/conf.d/*.conf`, included by `docker/supervisord.conf`: php-fpm (priority 10), scheduler (10, `user = app`), nginx (30). Adding a worker means adding a file there.
- **Never scale this service.** Two replicas double-fire every clock-in — the cache flags are per day, not per container, so both can pass the check in the same second. `numprocs = 1` guards the same mistake inside the container.
- nginx serves `public/` directly and only reaches PHP through an `internal` rewrite to `/index.php` — no `.php` path is reachable by URL. `clear_env = no` in the fpm pool is required: clearing it would leave `config()` with nulls, since every credential arrives as container env.
- `entrypoint` runs `php artisan optimize` on every start (skip with `SKIP_OPTIMIZE=true`). `bootstrap/cache` is baked into the image and *not* a volume, so it re-caches against the env the container was actually started with.
- Boot tasks run on **every** start (disable with `RUN_BOOT_TASKS=false`) and are safe to repeat: `migrate` skips what it has run and `holidays:sync` upserts on `(date, name)`. A `storage/framework/.holidays-synced-YYYY-MM` marker stops a restart from re-syncing the same month, and `flock` on `storage/framework/.boot.lock` serialises a hand-started second copy.
- **SQLite lives at `/data/database.sqlite` on its own volume**, not in the code tree. A volume mounted over `database/` would shadow `database/migrations` and freeze migrations at whatever the volume was created with.
- `storage/` is a volume too, so logs and the boot markers survive restarts.

## Scheduling

`routes/console.php` drives three jobs, all in `Asia/Jakarta`. They need a cron entry running `php artisan schedule:run` every minute; without it nothing fires.

| command | when | notes |
| --- | --- | --- |
| `attendance:clock in --window=07:00-07:29 --sleep` | every weekday minute in the window | clocks in once, at a random second |
| `attendance:clock out --window=16:35-17:30 --sleep` | every weekday minute in the window | same, for clocking out |
| `timesheet:fill` | the 20th at 18:00 | fills the current month |
| `holidays:sync` | the 1st at 03:00 | refreshes this year and next |
| `telegram:test` | manual | sends a sample report to check the bot wiring |

`ClockCommand` is written to be run every minute rather than once: the scheduler fires it ~30 times per window and cache flags decide what actually happens.

- The firing time is **drawn once per day to the second** and cached (`attendance:{in,out}:target:Y-m-d`), so every run in the window agrees on it and the stamp is never the same time two days running. `--sleep` waits out the remaining seconds of the drawn minute, since cron only wakes on the minute and the stamp would otherwise always land at `:00`.
- The window is compared **by minute, not by second**, and two things depend on it. Cron only wakes at `:00`, so a draw of `07:28:16` has to fire in the `07:28` run and sleep out the rest — comparing seconds defers it to `07:29` instead. And `between('07:00', '07:29')` never matches `07:29`, since it compares against a `now()` carrying microseconds. The scheduler's interval therefore runs **one minute past** the `--window` the command draws from (`07:00-07:30`, `16:35-17:31`), and `timezone()` must be chained **before** `between()` — `between()` resolves its interval the moment it is called, so a timezone set afterwards arrives too late and the window silently falls back to `config('app.timezone')`. Getting either wrong loses only the draws landing in the closing minute, roughly one working day a month, with no exception and no alert.
- `attendance:{in,out}:done:Y-m-d` stops a second attempt after a success, a weekend, or a holiday — otherwise a holiday would re-check the calendar every minute.
- A *failure* deliberately leaves the done flag unset so the next minute retries, but `attendance:{in,out}:alerted:Y-m-d` keeps that to one Telegram alert instead of one per minute.
- Order matters in `handle()`: the window is checked before the calendar, so minutes before the drawn time cost no HTTP at all.

`TelegramService::send()` never throws — a notification failure must not mark a successful clock-in as failed. It returns `false` and logs instead. Telegram's HTML parse mode is used, so anything interpolated from Quadrang goes through `escape()`.

## Config

`config/quadrang.php` reads `QUADRANG_BASE_URL`, `QUADRANG_USERNAME`, `QUADRANG_PASSWORD`, `QUADRANG_LATITUDE`, `QUADRANG_LONGITUDE`. Credentials and coordinates are env-only by design — no endpoint accepts them in a request body. `config/holidays.php` reads `HOLIDAY_API_BASE_URL`, `HOLIDAY_API_KEY`, `HOLIDAY_CACHE_TTL`. `config/telegram.php` reads `TELEGRAM_BOT_TOKEN`, `TELEGRAM_CHAT_ID`, `TELEGRAM_ENABLED`.

The cached session, the holiday calendar, and every scheduling flag live in the `database` cache store, so the `cache` table must be migrated — and clearing the cache mid-day resets the "already clocked in today" flags.
