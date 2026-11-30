<?php

namespace App\Console\Commands;

use App\Services\Analysis\AudioAnalyzer;
use App\Services\Crawl\YouTubeClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CalibrateAnalyzer extends Command
{
    protected $signature = 'music:calibrate
        {--tracks=1000 : How many tracks with Spotify features to learn from}';

    protected $description = 'Fit the local analyzer to Spotify\'s scale, using tracks that already have Spotify audio features.';

    /**
     * The library already holds Spotify's numbers for thousands of tracks. This analyses a
     * random sample of them and fits the analyzer so that its danceability, energy, valence
     * and so on land where Spotify's did. Accuracy on held-out tracks is printed.
     *
     * Analyses are cached, so an interrupted run resumes and a later, larger run reuses them.
     */
    public function handle(AudioAnalyzer $analyzer)
    {
        $rows = DB::table('track_data')
            ->join('track_sources', function ($join) {
                $join->on('track_sources.track_id', '=', 'track_data.track_id')->where('track_sources.type', 'youtube');
            })
            ->where('track_data.source', 'spotify')
            ->whereNotNull('track_data.energy')
            ->inRandomOrder()
            ->limit((int) $this->option('tracks'))
            ->get(['track_sources.external_id', 'track_data.danceability', 'track_data.energy', 'track_data.valence',
                   'track_data.acousticness', 'track_data.instrumentalness', 'track_data.liveness',
                   'track_data.speechiness']);

        if ($rows->count() < 60) {
            $this->error("Only {$rows->count()} tracks have both Spotify features and a YouTube source; at least 60 are needed.");
            return 1;
        }

        $path = storage_path('app/calibration-input.jsonl');
        $handle = fopen($path, 'w');
        foreach ($rows as $row) {
            $targets = (array) $row;
            unset($targets['external_id']);
            fwrite($handle, json_encode([
                'source' => YouTubeClient::watchUrl($row->external_id),
                'targets' => array_map(fn ($v) => $v === null ? null : (float) $v, $targets),
            ]) . "\n");
        }
        fclose($handle);

        $this->info("Analysing {$rows->count()} tracks. This takes a while the first time (about half a minute per track on a small server).");
        $report = $analyzer->calibrate($path, $rows->count());

        $this->table(
            ['feature', 'tracks', 'typical error', 'error if guessing the average', 'correlation'],
            collect($report['report'])->map(fn ($r, $name) => [
                $name, $r['tracks'], $r['mean_abs_error'], $r['baseline_abs_error'], $r['correlation'] ?? 'n/a',
            ])
        );
        $this->info(sprintf('Saved. %d tracks used, %d could not be analysed.', $report['tracks_used'], $report['tracks_failed']));
        $this->line('New analyses use the calibration from now on. To apply it to tracks already analysed locally: php artisan music:analyze --force --local-only');
        return 0;
    }
}
