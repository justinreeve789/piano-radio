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
 * Spotify has no audio, so each track is heard from its YouTube upload, or its SoundCloud
 * upload when there's no YouTube one.
 * YouTube artists: new uploads, new videos in playlists already imported as albums, and
 * new playlists (judged like albums).
 * SoundCloud artists: new albums and playlists (judged like albums), new tracks in the ones
 * already imported, and new loose uploads.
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
        private SoundCloudClient $soundcloud,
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
        if ($artist->soundcloud_id) {
            $totals = $this->add($totals, $this->soundcloudReleases($artist, $dryRun));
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
            // its upload found first.
            $uploads = [];
            foreach ($this->gate->sample($releaseTracks) as $sampled) {
                $upload = $this->findUpload($artist, $sampled);
                if ($upload) {
                    $uploads[$sampled->id] = $upload;
                }
            }

            if ($uploads) {
                $results = $this->analyzer->analyzeMany(array_map(fn ($u) => $u['listen_url'], $uploads));
                $decision = $this->gate->decide($results);
            } else {
                // Nothing to listen to yet. Import unpublished; tracks are judged one by
                // one as their sources turn up (music:youtube, then music:analyze).
                $decision = ['verdict' => 'review', 'reason' => 'no YouTube or SoundCloud audio found to check', 'style' => null];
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
                $upload = $uploads[$releaseTrack->id] ?? $this->findUpload($artist, $releaseTrack);
                if ($upload && !TrackSource::where('type', $upload['type'])->where('external_id', $upload['id'])->exists()) {
                    if ($upload['type'] === 'youtube') {
                        $this->importer->youtubeSource($track, $artist, $upload);
                    } else {
                        $this->importer->soundcloudSource($track, $artist, $upload);
                    }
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
     * Import a SoundCloud user's new albums, playlists and uploads.
     *
     * Albums and playlists come first, so a track that's on one is filed there rather than
     * with the loose uploads. A new album is judged from a sample of its tracks, like a new
     * YouTube playlist. Only the user's own uploads are taken from either: a playlist can
     * hold other people's tracks, and those belong to other artists.
     *
     * @param  int|null  $scan     newest uploads to look at (default analyzer.update.channel_scan)
     * @param  bool      $trusted  publish everything playable; the analysis is only information
     * @param  bool      $listen   false: import only, and leave listening to music:analyze
     */
    public function soundcloudReleases(Artist $artist, bool $dryRun = false, ?int $scan = null,
                                       bool $trusted = false, bool $listen = true): array
    {
        $totals = ['albums' => 0, 'rejected' => 0, 'tracks' => 0, 'published' => 0];
        $userId = (string) $artist->soundcloud_id;
        $user = $this->soundcloud->user($userId);
        if (!$user) {
            $this->say($artist, 'SoundCloud user ' . $userId . ' not found');
            return $totals;
        }

        foreach ($this->soundcloud->userPlaylists($userId) as $listed) {
            $album = Album::where('soundcloud_id', 'playlist:' . $listed['id'])->first();
            // Rejected before, or not changed since it was last imported.
            if ($album && (!$album->is_usable
                || (!empty($listed['last_modified']) && $album->updated_at && $album->updated_at->gte($listed['last_modified'])))) {
                continue;
            }

            $playlist = $this->soundcloud->playlist($listed['id']);
            $uploads = $playlist ? $this->newSoundCloudTracks($artist, $playlist['tracks'], $userId, true) : [];
            if (!$uploads) {
                if ($album && $playlist && !$dryRun) {
                    $album->touch(); // nothing new; don't fetch it again until it changes
                }
                continue;
            }

            if (!$album) {
                $decision = [];
                if (!$trusted && $listen) {
                    $results = $this->analyzer->analyzeMany(
                        array_map(fn ($u) => SoundCloudClient::trackUrl($u['id']), $this->gate->sample($uploads))
                    );
                    $decision = $this->gate->decide($results);
                    $this->say($artist, sprintf('SoundCloud %s "%s": %s%s', $playlist['is_album'] ? 'album' : 'playlist',
                        $playlist['title'], $decision['verdict'], $decision['reason'] ? ' (' . $decision['reason'] . ')' : ''));
                    if ($decision['verdict'] === 'error') {
                        continue; // retried on the next run
                    }
                }
                if ($dryRun) {
                    $this->say($artist, sprintf('%d new track(s) on "%s"', count($uploads), $playlist['title']));
                    continue;
                }
                $album = $this->importer->soundcloudPlaylistAlbum($artist, $playlist, $decision);
                if (($decision['verdict'] ?? null) === 'reject') {
                    $totals['rejected']++;
                    continue;
                }
                $totals['albums']++;
            }
            $totals = $this->add($totals, $this->importSoundCloudTracks($artist, $album, $uploads, $dryRun, $trusted, $listen));
        }

        $uploads = $this->newSoundCloudTracks($artist,
            $this->soundcloud->userTracks($userId, $scan ?? (int) config('analyzer.update.channel_scan')), $userId);
        if ($uploads) {
            $album = $dryRun ? null : $this->importer->soundcloudUploadsAlbum($artist, $user, $uploads[0]['image_url']);
            $totals = $this->add($totals, $this->importSoundCloudTracks($artist, $album, $uploads, $dryRun, $trusted, $listen));
        }

        return $totals;
    }

    /**
     * Import one SoundCloud album or playlist as an album of $artist: the tracks its owner
     * uploaded. Each track is judged on its own (the person asked for this album).
     */
    public function soundcloudPlaylist(Artist $artist, array $playlist, bool $dryRun = false,
                                       bool $trusted = false, bool $listen = true): array
    {
        $uploads = $this->newSoundCloudTracks($artist, $playlist['tracks'], $playlist['user_id'], true);
        if (!$uploads) {
            return ['albums' => 0, 'tracks' => 0, 'published' => 0];
        }
        $album = $dryRun ? null : $this->importer->soundcloudPlaylistAlbum($artist, $playlist);
        return ['albums' => $album && $album->wasRecentlyCreated ? 1 : 0]
            + $this->importSoundCloudTracks($artist, $album, $uploads, $dryRun, $trusted, $listen);
    }

    /**
     * Import single SoundCloud uploads into the album of the uploader's loose tracks.
     */
    public function soundcloudUploads(Artist $artist, array $user, array $uploads, bool $dryRun = false,
                                      bool $trusted = false, bool $listen = true): array
    {
        $uploads = $this->newSoundCloudTracks($artist, $uploads, $user['id']);
        if (!$uploads) {
            return ['tracks' => 0, 'published' => 0];
        }
        $album = $dryRun ? null : $this->importer->soundcloudUploadsAlbum($artist, $user, $uploads[0]['image_url']);
        return $this->importSoundCloudTracks($artist, $album, $uploads, $dryRun, $trusted, $listen);
    }

    /**
     * Add SoundCloud uploads to an album and listen to the new ones.
     */
    private function importSoundCloudTracks(Artist $artist, ?Album $album, array $uploads, bool $dryRun,
                                            bool $trusted, bool $listen): array
    {
        if ($dryRun || !$album) {
            $this->say($artist, sprintf('%d new SoundCloud track(s)%s', count($uploads), $album ? ' for "' . $album->name . '"' : ''));
            return ['tracks' => 0, 'published' => 0];
        }

        $new = [];
        $linked = 0;
        foreach ($uploads as $upload) {
            $track = $this->importer->soundcloudTrack($artist, $album, $upload, $upload['position'] ?? 0, $trusted);
            if ($track->wasRecentlyCreated) {
                $new[] = $track;
            } else {
                $linked++;
            }
        }
        if ($linked) {
            $this->say($artist, sprintf('%d SoundCloud upload(s) added as another source of tracks already here', $linked));
        }

        $totals = $listen
            ? $this->listen($new)
            : ['tracks' => count($new), 'published' => $trusted ? count($new) : 0];

        if (!$album->image_url && !empty($uploads[0]['image_url'])) {
            $album->image_url = $uploads[0]['image_url'];
        }
        $album->total_tracks = 0; // have fixData() recount
        $album->fixData();
        $album->total_tracks = Track::where('album_id', $album->id)->count();
        $album->save();

        return $totals;
    }

    /**
     * The uploads worth importing: the user's own, playable in full, track-like (see
     * ContentGate::isTrackLike), and not a source of any track yet. Unplayable ones (mostly
     * 30-second previews of label releases) are counted in the log.
     */
    private function newSoundCloudTracks(Artist $artist, array $uploads, string $userId, bool $numbered = false): array
    {
        $kept = [];
        $unplayable = [];
        foreach (array_values($uploads) as $i => $upload) {
            if ($numbered) {
                $upload['position'] = $i + 1;
            }
            if ((string) $upload['channel_id'] !== $userId) {
                continue;
            }
            if (!$upload['playable']) {
                $unplayable[$upload['unplayable_reason']] = ($unplayable[$upload['unplayable_reason']] ?? 0) + 1;
                continue;
            }
            if ($this->gate->isTrackLike($upload)) {
                $kept[] = $upload;
            }
        }
        foreach ($unplayable as $reason => $count) {
            $this->say($artist, sprintf('skipped %d SoundCloud track(s): %s', $count, $reason));
        }

        $known = TrackSource::where('type', 'soundcloud')
            ->whereIn('external_id', array_column($kept, 'id'))
            ->pluck('external_id')
            ->all();
        return array_values(array_filter($kept, fn ($upload) => !in_array($upload['id'], $known)));
    }

    /**
     * Where to hear a Spotify track: its YouTube upload, else its SoundCloud upload.
     *
     * @return array|null the video or upload, plus 'type' and 'listen_url'
     */
    private function findUpload(Artist $artist, object $spotifyTrack): ?array
    {
        $video = $this->youtube->findTrack($artist->name, $spotifyTrack->name, (int) $spotifyTrack->duration_ms);
        if ($video) {
            return $video + ['type' => 'youtube', 'listen_url' => YouTubeClient::watchUrl($video['id'])];
        }
        try {
            $upload = $this->soundcloud->findTrack($artist->name, $spotifyTrack->name, (int) $spotifyTrack->duration_ms);
        } catch (\RuntimeException $e) {
            $upload = null; // SoundCloud being down shouldn't stop the Spotify import
        }
        return $upload ? $upload + ['type' => 'soundcloud', 'listen_url' => SoundCloudClient::trackUrl($upload['id'])] : null;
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
