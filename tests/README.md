# Tests

```
composer install
vendor/bin/phpunit                      # regular suite
vendor/bin/phpunit --group known-bugs   # tests that document current bugs (expected to fail)

npm test                                # player logic (Node's built-in test runner, no install needed)
```

Requires PHP 8.4 or newer (tested on 8.5) and Node 20.19 / 22.12 or newer.

## How the suite is set up

- **Database.** Tests run on in-memory SQLite (set in `phpunit.xml`). The real migrations
  are MySQL-only, so `tests/Support/BuildsSchema.php` recreates the tables by hand. If you
  change a migration, update that file too. Tests that need the database extend
  `Tests\DatabaseTestCase`.
- **Environment.** The app reads settings with `getenv()` / `$_ENV` directly, so
  `phpunit.xml` sets them as forced `<env>` values (site model `Piano`, `APP_URL=http://localhost`, and so on).
- **Schedule.** `TrackController::getTrackSchedule()` gets its rows from a MySQL-only query.
  `tests/Support/FakeScheduleSettings.php` swaps in a settings model that reads fixed rows
  from a `fake_schedule` table, and the clock (`TrackController::now()`, which returns the
  date and the second of the day together) is mocked.
- **Assets.** Page tests call `withoutVite()` so they don't need built CSS or JS.

- **Analysis and crawling.** Tests of `music:analyze`, `music:updateartists`, `music:discover` and
  `music:addsoundcloud` extend `Tests\Support\AnalysisTestCase`, which swaps in an in-memory Spotify
  (`FakeSpotify`), YouTube (`FakeYouTube`) and SoundCloud (`FakeSoundCloud`) and a fake analyzer
  (`FakesAnalyzer`) where each video id (or SoundCloud track, as `sc:<id>`) "sounds like" whatever
  the test says. No network, Python or audio is involved. `SoundCloudClient` itself is tested
  against canned API responses with `Http::fake()`. The analyzer itself has its
  own tests in `analyzer/tests` (pytest).

## Not covered

These need MySQL or outside services and have no tests:

- `Settings::generateSql()`, `updateGeneratedData()`, `updateBitmasks()` and `updateArtistTrackCounts()`
  (MySQL user variables, `RAND(seed)`, multi-table `UPDATE`)
- looking up artists by name on `/{name}` and `/{name}/listen` (`REGEXP_REPLACE`)
- `MusicData`, `YoutubeParse` and the older artisan commands (Spotify, YouTube and youtube-dl)

You could cover them later with a MySQL service in CI and the `@group mysql` annotation.
