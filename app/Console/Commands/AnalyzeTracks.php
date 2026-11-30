<?php

namespace App\Console\Commands;

use App\Models\Track;
use App\Models\TrackAnalysis;
use App\Services\Analysis\AudioAnalyzer;
use App\Services\Analysis\SpotifyCatalog;
use App\Services\Analysis\TrackAnalyzer;
use App\Services\Crawl\CatalogImporter;
use Illuminate\Console\Command;

class AnalyzeTracks extends Command
{
    protected $signature = 'music:analyze
        {--track=* : Analyse these track ids}
        {--artist= : Only tracks by this artist id}
        {--limit=50 : Most tracks to listen to in one run}
        {--audit : Listen to published tracks that have never been analysed (changes nothing about them)}
        {--force : Analyse again even if there is already a result}
        {--local-only : Don\'t ask Spotify; use the local analyzer for everything}
        {--doctor : Check that the analyzer is installed and stop}';

    protected $description = 'Get audio features for tracks: from Spotify where it still provides them, otherwise by analysing the audio.';

    private const BATCH = 8; // tracks per analyzer run; the model loads once per run

    public function handle(AudioAnalyzer $analyzer, SpotifyCatalog $spotify, TrackAnalyzer $tracks, CatalogImporter $importer)
    {
        if ($this->option('doctor')) {
            [$ok, $report] = $analyzer->doctor();
            foreach ($report as $name => $value) {
                $this->line(str_pad($name, 20) . $value);
            }
            return $ok ? 0 : 1;
        }

        $spotifyFirst = !$this->option('local-only');

        // 1. Spotify first: tracks with a Spotify id and no features yet need no listening,
        //    if Spotify will still answer.
        $fromSpotify = 0;
        if ($spotifyFirst && $spotify->audioFeaturesAvailable() && !$this->option('track')) {
            $query = Track::doesntHave('trackData')->whereNotNull('spotify_id');
            if ($this->option('artist')) {
                $query->where('artist_id', $this->option('artist'));
            }
            foreach ($query->cursor() as $track) {
                $features = $spotify->audioFeatures($track->spotify_id);
                if (!$spotify->audioFeaturesAvailable()) {
                    $this->warn('Spotify refused the audio-features request (the endpoint is closed to this app). Analysing locally instead.');
                    break;
                }
                if ($features) {
                    $importer->storeFeatures($track, $features, 'spotify', null);
                    $fromSpotify++;
                }
            }
        }

        // 2. Everything Spotify couldn't cover is listened to.
        $counts = ['accept' => 0, 'review' => 0, 'reject' => 0, 'failed' => 0];
        $selected = $this->selection()->limit((int) $this->option('limit'))->get();

        foreach ($selected->chunk(self::BATCH) as $batch) {
            foreach ($tracks->analyze($batch, $spotifyFirst) as $trackId => $result) {
                $track = $batch->firstWhere('id', $trackId);
                if (!$result->ok()) {
                    $counts['failed']++;
                    $this->error(sprintf('#%d %s: %s', $trackId, $track->name, $result->error()));
                    continue;
                }
                $counts[$result->verdict()]++;
                $this->line(sprintf(
                    '#%d %-40s %-7s %-12s piano %.2f  vocals %.2f  %s',
                    $trackId,
                    mb_strimwidth($track->name, 0, 40, '…'),
                    $result->verdict(),
                    $result->style(),
                    $result->score('piano'),
                    $result->score('vocals'),
                    $result->reason() ?? ''
                ));
            }
        }

        $this->info(sprintf(
            '%d from Spotify. Listened to %d: %d accepted, %d for review, %d rejected, %d failed.',
            $fromSpotify,
            array_sum($counts),
            $counts['accept'],
            $counts['review'],
            $counts['reject'],
            $counts['failed']
        ));
        if ($this->option('audit') && array_sum($counts) > $counts['failed']) {
            $this->line('These tracks are already in your library, so "review" and "reject" here are the gate\'s mistakes (or tracks worth a second listen). Nothing was unpublished.');
        }

        return 0;
    }

    private function selection()
    {
        // Tracks that can be heard: a YouTube video or a SoundCloud upload (see
        // CatalogImporter::listenableSource()).
        $query = Track::whereHas('trackSources', fn ($q) => $q->whereIn('type', ['youtube', 'soundcloud'])
            ->where(fn ($s) => $s->whereNull('external_id3')->orWhere('external_id3', '!=', CatalogImporter::GUESSED)))
            ->orderBy('id');

        if ($this->option('artist')) {
            $query->where('artist_id', $this->option('artist'));
        }
        if ($this->option('track')) {
            return $query->whereIn('id', $this->option('track'));
        }
        if ($this->option('force')) {
            return $query;
        }
        if ($this->option('audit')) {
            return $query->where('is_usable', 1)->doesntHave('analysis');
        }

        // Default: no audio features yet, or added by a crawler and still waiting to be heard.
        return $query->where(function ($q) {
            $q->doesntHave('trackData')
                ->orWhereHas('analysis', fn ($a) => $a->where('verdict', TrackAnalysis::PENDING));
        });
    }
}
