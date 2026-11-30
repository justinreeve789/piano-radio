<?php

namespace App\Services\Analysis;

use App\Models\Album;
use App\Models\Artist;
use App\Models\Track;
use App\Models\TrackSource;
use App\Services\Crawl\CatalogImporter;
use App\Services\Crawl\YouTubeClient;

/**
 * Gets audio features and an analysis for tracks: Spotify first, then our own analyzer.
 */
class TrackAnalyzer
{
    public function __construct(
        private AudioAnalyzer $analyzer,
        private SpotifyCatalog $spotify,
        private CatalogImporter $importer,
    ) {
    }

    /**
     * Spotify's audio features for a track, or null if Spotify can't provide them.
     *
     * A track that came from YouTube has no Spotify id, so it is looked up by artist and
     * title first; a match (same artist, same title, same length) is remembered on the track.
     */
    public function spotifyFeatures(Track $track): ?array
    {
        if (!$this->spotify->audioFeaturesAvailable()) {
            return null;
        }

        if (!$track->spotify_id) {
            $artist = Artist::find($track->artist_id);
            if (!$artist) {
                return null;
            }
            $match = $this->spotify->findTrack(
                $artist->name,
                self::cleanTitle($track->name, $artist->name),
                (int) $track->duration_ms
            );
            if (!$match || Track::where('spotify_id', $match->id)->exists()) {
                return null;
            }
            $track->spotify_id = $match->id;
            $track->isrc = $track->isrc ?: ($match->external_ids->isrc ?? null);
            $track->save();
        }

        return $this->spotify->audioFeatures($track->spotify_id);
    }

    /**
     * Listen to tracks and record what was heard. Tracks without a YouTube source are skipped.
     *
     * @param  iterable<Track>  $tracks
     * @return array<int, AnalysisResult>  keyed by track id
     */
    public function analyze(iterable $tracks, bool $spotifyFirst = true): array
    {
        $urls = [];
        $byId = [];
        foreach ($tracks as $track) {
            $source = TrackSource::where('track_id', $track->id)->where('type', 'youtube')->first();
            if ($source) {
                $urls[$track->id] = YouTubeClient::watchUrl($source->external_id);
                $byId[$track->id] = $track;
            }
        }

        $heard = $this->analyzer->analyzeMany(array_values($urls));

        $results = [];
        foreach ($urls as $trackId => $url) {
            $track = $byId[$trackId];
            $result = $heard[$url];
            $album = $track->album_id ? Album::find($track->album_id) : null;
            $this->importer->record(
                $track,
                $result,
                $spotifyFirst ? $this->spotifyFeatures($track) : null,
                $album ? [$album->name] : []
            );
            $results[$trackId] = $result;
        }
        return $results;
    }

    /**
     * The bare title from a video title, for matching against Spotify:
     * "Silhouettes \\ Original by Jacob's Piano" and "Jacob's Piano - Silhouettes (Official Video)"
     * both become "Silhouettes".
     */
    public static function cleanTitle(string $title, string $artistName): string
    {
        $artist = SpotifyCatalog::normalize($artistName);
        $bare = preg_replace('/\s*[\(\[\{][^\)\]\}]*[\)\]\}]/u', '', $title);
        $parts = preg_split('/\s+[-–—|~:]+\s+|\s*\\\\+\s*|\s*\/\/+\s*|\s+\|\s*|\s*\|\s+/u', $bare);

        foreach ($parts as $part) {
            $normalized = SpotifyCatalog::normalize($part);
            if ($normalized !== '' && ($artist === '' || !str_contains($normalized, $artist))) {
                return trim($part, " \t\"'“”‘’");
            }
        }
        return trim($bare);
    }
}
