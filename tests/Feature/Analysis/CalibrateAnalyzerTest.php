<?php

namespace Tests\Feature\Analysis;

use App\Services\Crawl\CatalogImporter;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\Support\AnalysisTestCase;

class CalibrateAnalyzerTest extends AnalysisTestCase
{
    private function library(int $spotifyTracks): void
    {
        $artist = $this->createArtist();
        $importer = app(CatalogImporter::class);
        for ($n = 1; $n <= $spotifyTracks; $n++) {
            $track = $this->createTrack(null, $artist, ['spotify_id' => "sp$n"]);
            $this->createYoutubeSource($track, sprintf('video%06d', $n));
            $importer->storeFeatures($track, ['energy' => 0.1 + $n / 1000, 'valence' => 0.2, 'danceability' => 0.3,
                'acousticness' => 0.99, 'instrumentalness' => 0.9, 'liveness' => 0.1, 'speechiness' => 0.04, 'tempo' => 90], 'spotify', null);
        }
    }

    public function testItLearnsOnlyFromTracksThatHaveSpotifyFeaturesAndAVideo(): void
    {
        $this->library(70);
        // Not usable as training data: analysed locally, or no video to listen to.
        $local = $this->createTrack(null, null);
        $this->createYoutubeSource($local, 'localvideo1');
        app(CatalogImporter::class)->storeFeatures($local, ['energy' => 0.5], 'local', '1.0.0');
        app(CatalogImporter::class)->storeFeatures($this->createTrack(null, null, ['spotify_id' => 'nosource']), ['energy' => 0.5], 'spotify', null);

        $rows = [];
        Process::fake(function (PendingProcess $process) use (&$rows) {
            $command = $process->command;
            $this->assertSame('calibrate', $command[3]);
            $input = $command[array_search('--input', $command) + 1];
            $rows = array_map(fn ($line) => json_decode($line, true), file($input, FILE_IGNORE_NEW_LINES));
            return Process::result(json_encode(['output' => 'models/calibration.joblib', 'tracks_used' => 69, 'tracks_failed' => 1,
                'report' => ['energy' => ['tracks' => 69, 'mean_abs_error' => 0.031, 'baseline_abs_error' => 0.094, 'correlation' => 0.91]]]));
        });

        $this->artisan('music:calibrate')
            ->expectsOutputToContain('Analysing 70 tracks')
            ->expectsOutputToContain('69 tracks used, 1 could not be analysed')
            ->assertExitCode(0);

        $this->assertCount(70, $rows);
        $this->assertStringStartsWith('https://www.youtube.com/watch?v=video', $rows[0]['source']);
        $this->assertSame(['danceability', 'energy', 'valence', 'acousticness', 'instrumentalness', 'liveness', 'speechiness'],
            array_keys($rows[0]['targets']));
        $this->assertIsFloat($rows[0]['targets']['energy']);
    }

    public function testItRefusesToCalibrateOnTooFewTracks(): void
    {
        $this->library(10);
        $this->artisan('music:calibrate')->expectsOutputToContain('at least 60 are needed')->assertExitCode(1);
        Process::assertNothingRan();
    }

    public function testAFailedCalibrationReportsTheAnalyzersError(): void
    {
        $this->library(60);
        Process::fake(fn () => Process::result('', 'Only 12 usable tracks; need at least 60 to calibrate.', 1));
        $this->expectExceptionMessage('Only 12 usable tracks');
        $this->artisan('music:calibrate')->run();
    }
}
