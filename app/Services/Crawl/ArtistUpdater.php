<?php

namespace App\Services\Crawl;

use App\Models\Album;
use App\Models\Artist;
use App\Models\Track;
use App\Models\TrackSource;
use App\Services\Analysis\AudioAnalyzer;
use App\Services\Analysis\SpotifyCatalog;
use App\Services\Analysis\TrackAnalyzer;
use Illuminate\Support\Facades\DB;

/**
 * Finds an artist's new releases and adds the ones that are piano music without vocals.
 *
 * Spotify artists: new albums and singles. Each album is judged from a sample of its
 * tracks before anything is imported, then every imported track is listened to on its own.
 * YouTube artists: new uploads, new videos in playlists already imported as albums, and
 * new playlists (judged like albums).
 */
class ArtistUpdater
{
    /** @var callable(string): void */
    private $log;

    public function __construct(
        private YouTubeClient $youtube,
        private SpotifyCatalog $spotify,
        private AudioAnalyzer $analyzer,
        private ContentGate $gate,
        private CatalogImporter $importer,
        private TrackAnalyzer $tracks,
    ) {
        $this->log = fn (string $line) => null;
    }

    public function logTo(callable $log): static
    {
        $this->log = $log;
        return $this;
    }

    /**
     * @return array{albums: int, rejected: int, tracks: int, published: int}
     */
    public function update(Artist $artist, bool $dryRun = false): array
    {
        $totals = ['albums' => 0, 'rejected' => 0, 'tracks' => 0, 'published' => 0];

        if ($artist->spotify_id) {
            $totals = $this->add($totals, $this->spotifyReleases($artist, $dryRun));
        }
        if ($artist->youtube_id) {
            $totals = $this->add($totals, $this->youtubeUploads($artist, $dryRun));
        }

        if (!$dryRun) {
            $artist->crawled_at = now();
            $artist->save();
        }
        return $totals;
    }

    /**
     * Import the artist's Spotify albums that aren't in the catalogue yet.
     */
    public function spotifyReleases(Artist $artist, bool $dryRun = false): array
    {
        $totals = ['albums' => 0, 'rejected' => 0, 'tracks' => 0, 'published' => 0];

        $knownNames = DB::table('albums')
            ->join('artist_albums', 'albums.id', '=', 'artist_albums.album_id')
            ->where('artist_albums.artist_id', $artist->id)
            ->pluck('albums.name')
            ->map(fn ($name) => SpotifyCatalog::normalize($name))
            ->all();

        foreach ($this->spotify->artistAlbums($artist->spotify_id) as $release) {
            // Already here, by id or (for re-releases and regional duplicates) by name.
            if (Album::where('spotify_id', $release->id)->exists()
                || in_array(SpotifyCatalog::normalize($release->name), $knownNames)) {
                continue;
            }
            $knownNames[] = SpotifyCatalog::normalize($release->name);

            $releaseTracks = $this->spotify->albumTracks($release->id);
            if (!$releaseTracks) {
                continue;
            }

            // Listen to a sample. Spotify gives us no audio, so each sampled track needs
            // its YouTube upload found first.
            $videos = [];
            foreach ($this->gate->sample($releaseTracks) as $sampled) {
                $video = $this->youtube->findTrack($artist->name, $sampled->name, (int) $sampled->duration_ms);
                if ($video) {
                    $videos[$sampled->id] = $video;
                }
            }

            if ($videos) {
                $results = $this->analyzer->analyzeMany(array_map(fn ($v) => YouTubeClient::watchUrl($v['id']), $videos));
                $decision = $this->gate->decide($results);
            } else {
                // Nothing to listen to yet. Import unpublished; tracks are judged one by
                // one as their sources turn up (music:youtube, then music:analyze).
                $decision = ['verdict' => 'review', 'reason' => 'no YouTube audio found to check', 'style' => null];
            }

            $this->say($artist, sprintf('album "%s": %s%s', $release->name, $decision['verdict'],
                $decision['reason'] ? ' (' . $decision['reason'] . ')' : ''));

            if ($decision['verdict'] === 'error' || $dryRun) {
                continue; // an error is retried on the next run
            }
            if ($decision['verdict'] === 'reject') {
                $this->importer->spotifyAlbum($artist, $release, $decision); // remembered, so it isn't checked again
                $totals['rejected']++;
                continue;
            }

            $album = $this->importer->spotifyAlbum($artist, $release, $decision);
            $imported = [];
            foreach ($releaseTracks as $releaseTrack) {
                $track = $this->importer->spotifyTrack($artist, $album, $releaseTrack);
                $video = $videos[$releaseTrack->id]
                    ?? $this->youtube->findTrack($artist->name, $releaseTrack->name, (int) $releaseTrack->duration_ms);
                if ($video && !TrackSource::where('type', 'youtube')->where('external_id', $video['id'])->exists()) {
                    $this->importer->youtubeSource($track, $artist, $video);
                }
                $imported[] = $track;
            }

            $totals['albums']++;
            $totals = $this->add($totals, $this->listen($imported));
        }

        return $totals;
    }

    /**
     * Import new videos from the artist's YouTube channel.
     */
    public function youtubeUploads(Artist $artist, bool $dryRun = false): array
    {
        $totals = ['albums' => 0, 'rejected' => 0, 'tracks' => 0, 'published' => 0];

        $albums = DB::table('albums')
            ->join('artist_albums', 'albums.id', '=', 'artist_albums.album_id')
            ->where('artist_albums.artist_id', $artist->id)
            ->whereNotNull('albums.youtube_id')
            ->pluck('albums.id', 'albums.youtube_id');

        // The artist's loose uploads live in one album keyed by the channel id.
        if (isset($albums[$artist->youtube_id])) {
            $channel = $this->youtube->channel($artist->youtube_id, config('analyzer.update.channel_scan'));
            if ($channel) {
                $album = Album::find($albums[$artist->youtube_id]);
                $totals = $this->add($totals, $this->importVideos($artist, $album, $channel['videos'], $dryRun));
            }
        }

        // Artists imported playlist-by-playlist: new videos in those, and new playlists.
        $playlistAlbums = $albums->except($artist->youtube_id);
        if ($playlistAlbums->isEmpty()) {
            return $totals;
        }

        foreach ($playlistAlbums as $playlistId => $albumId) {
            $album = Album::find($albumId);
            if (!$album->is_usable) {
                continue;
            }
            $playlist = $this->youtube->playlist($playlistId);
            if ($playlist) {
                $totals = $this->add($totals, $this->importVideos($artist, $album, $playlist['videos'], $dryRun));
            }
        }

        foreach ($this->youtube->channelPlaylists($artist->youtube_id) as $listed) {
            if (Album::where('youtube_id', $listed['id'])->exists()) {
                continue;
            }
            $playlist = $this->youtube->playlist($listed['id']);
            $videos = $playlist ? $this->newTrackVideos($playlist['videos']) : [];
            if (!$videos) {
                continue;
            }

            $results = $this->analyzer->analyzeMany(
                array_map(fn ($v) => YouTubeClient::watchUrl($v['id']), $this->gate->sample($videos))
            );
            $decision = $this->gate->decide($results);
            $this->say($artist, sprintf('playlist "%s": %s%s', $listed['title'], $decision['verdict'],
                $decision['reason'] ? ' (' . $decision['reason'] . ')' : ''));

            if ($decision['verdict'] === 'error' || $dryRun) {
                continue;
            }
            $album = $this->importer->youtubeAlbum($artist, $listed['id'], $listed['title'], $decision);
            if ($decision['verdict'] === 'reject') {
                $totals['rejected']++;
                continue;
            }
            $totals['albums']++;
            $totals = $this->add($totals, $this->importVideos($artist, $album, $videos, false));
        }

        return $totals;
    }

    /**
     * Add the videos that aren't in the catalogue yet to an album, and listen to them.
     */
    public function importVideos(Artist $artist, Album $album, array $videos, bool $dryRun = false, ?int $limit = null): array
    {
        $videos = $this->newTrackVideos($videos);
        if ($limit !== null) {
            $videos = array_slice($videos, 0, $limit);
        }
        if (!$videos) {
            return ['tracks' => 0, 'published' => 0];
        }
        if ($dryRun) {
            $this->say($artist, sprintf('%d new video(s) for "%s"', count($videos), $album->name));
            return ['tracks' => 0, 'published' => 0];
        }

        $tracks = array_map(fn ($video) => $this->importer->youtubeTrack($artist, $album, $video), $videos);
        $totals = $this->listen($tracks);

        if (!$album->image_url) {
            $album->image_url = 'https://i.ytimg.com/vi/' . $videos[0]['id'] . '/hqdefault.jpg';
        }
        $album->total_tracks = 0; // have fixData() recount
        $album->fixData();
        $album->total_tracks = Track::where('album_id', $album->id)->count();
        $album->save();

        return $totals;
    }

    /** Track-length videos that no track uses as its source yet. */
    private function newTrackVideos(array $videos): array
    {
        $videos = array_values(array_filter($videos, fn ($video) => $this->gate->isTrackLike($video)));
        $known = TrackSource::where('type', 'youtube')
            ->whereIn('external_id', array_column($videos, 'id'))
            ->pluck('external_id')
            ->all();
        return array_values(array_filter($videos, fn ($video) => !in_array($video['id'], $known)));
    }

    /**
     * Analyse newly imported tracks in batches. Each is published or held by its own verdict.
     */
    private function listen(array $tracks): array
    {
        $published = 0;
        foreach (array_chunk($tracks, 8) as $batch) {
            foreach ($this->tracks->analyze($batch) as $trackId => $result) {
                $track = Track::find($trackId);
                $published += $track->is_usable ? 1 : 0;
                ($this->log)(sprintf(
                    '    %s %s%s',
                    $track->is_usable ? '+' : '-',
                    $track->name,
                    $result->ok() ? ($result->reason() ? ' [' . $result->reason() . ']' : '') : ' [' . $result->error() . ']'
                ));
            }
        }
        return ['tracks' => count($tracks), 'published' => $published];
    }

    private function say(Artist $artist, string $message): void
    {
        ($this->log)(sprintf('  %s: %s', $artist->name, $message));
    }

    private function add(array $totals, array $more): array
    {
        foreach ($more as $key => $value) {
            $totals[$key] = ($totals[$key] ?? 0) + $value;
        }
        return $totals;
    }
}
