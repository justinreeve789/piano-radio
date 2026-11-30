<?php

namespace App\Services\Crawl;

use App\Models\Album;
use App\Models\Artist;
use App\Models\ArtistSite;
use App\Models\Track;
use App\Models\TrackAnalysis;
use App\Models\TrackData;
use App\Models\TrackSource;
use App\Services\Analysis\AnalysisResult;
use App\Services\Analysis\SpotifyCatalog;
use App\Services\Analysis\TrackAnalyzer;
use Illuminate\Support\Facades\DB;

/**
 * Writes what the crawlers find into the catalogue: artists, albums, tracks, sources,
 * analyses and tags. No decisions are made here; see ContentGate for those.
 */
class CatalogImporter
{
    /** external_id3 of a source found by a loose search match (the old music:getsoundcloud). */
    public const GUESSED = 'notaperfectmatch';

    public function __construct(private ContentGate $gate, private SpotifyCatalog $spotify)
    {
    }

    // ---------------------------------------------------------------- artists and albums

    public function youtubeArtist(array $channel): Artist
    {
        $artist = Artist::where('youtube_id', $channel['id'])->first() ?? new Artist();
        if (!$artist->exists) {
            $artist->youtube_id = $channel['id'];
            $artist->name = $channel['name'];
            $artist->image_url = $channel['image_url'] ?? '/images/profile-placeholder.png';
            $artist->save();
        }
        $this->youtubeSite($artist, $channel['id']);
        return $artist;
    }

    public function spotifyArtist(object $spotifyArtist, ?array $channel = null): Artist
    {
        $artist = Artist::where('spotify_id', $spotifyArtist->id)->first() ?? new Artist();
        if (!$artist->exists) {
            $artist->spotify_id = $spotifyArtist->id;
            $artist->name = $spotifyArtist->name;
            $artist->image_url = $spotifyArtist->images[0]->url ?? ($channel['image_url'] ?? null);
            $artist->save();
        }
        if ($channel) {
            $this->youtubeSite($artist, $channel['id']);
        }
        return $artist;
    }

    /** The single album that holds a channel's loose uploads (keyed by the channel id). */
    public function uploadsAlbum(Artist $artist, array $channel): Album
    {
        return $this->youtubeAlbum($artist, $channel['id'], $channel['name']);
    }

    public function youtubeAlbum(Artist $artist, string $youtubeId, string $name, array $decision = []): Album
    {
        $album = Album::where('youtube_id', $youtubeId)->first() ?? new Album();
        if (!$album->exists) {
            $album->name = $name;
            $album->total_tracks = 0; // fixData() counts them once the tracks are in
            $album->youtube_id = $youtubeId;
            $this->stamp($album, $decision);
            $album->save();
        }
        $this->link('artist_albums', ['artist_id' => $artist->id, 'album_id' => $album->id]);
        return $album;
    }

    public function spotifyAlbum(Artist $artist, object $spotifyAlbum, array $decision = []): Album
    {
        $album = Album::where('spotify_id', $spotifyAlbum->id)->first() ?? new Album();
        if (!$album->exists) {
            $this->stamp($album, $decision);
            $album->saveFromSpotifyData($spotifyAlbum);
        }
        $this->link('artist_albums', ['artist_id' => $artist->id, 'album_id' => $album->id]);
        return $album;
    }

    // ---------------------------------------------------------------------------- tracks

    /**
     * Add a YouTube video as a track of an album. The track starts unpublished; call
     * record() with its analysis to publish it.
     */
    public function youtubeTrack(Artist $artist, Album $album, array $video): Track
    {
        $existing = TrackSource::where('type', 'youtube')->where('external_id', $video['id'])->first();
        if ($existing) {
            return Track::findOrFail($existing->track_id);
        }

        $track = new Track();
        $track->is_usable = false;
        $track->saveFromYouTubeData((object) ['title' => $video['title'], 'duration' => $video['duration'] ?? 0],
            $album->id, $artist->id);
        $this->linkTrack($artist, $album, $track);
        $this->youtubeSource($track, $artist, $video);
        $this->markPending($track);
        return $track;
    }

    /**
     * Add a Spotify track of an album. Starts unpublished, like youtubeTrack().
     */
    public function spotifyTrack(Artist $artist, Album $album, object $spotifyTrack): Track
    {
        $track = Track::where('spotify_id', $spotifyTrack->id)->first();
        if (!$track) {
            $track = new Track();
            $track->album_id = $album->id;
            $track->artist_id = $artist->id;
            $track->is_usable = false;
            $track->isrc = $spotifyTrack->external_ids->isrc ?? null;
            $track->saveFromSpotifyData($spotifyTrack);
            $this->markPending($track);
        }
        $this->linkTrack($artist, $album, $track);
        return $track;
    }

    /**
     * Attach a YouTube video as the track's playable source.
     */
    public function youtubeSource(Track $track, Artist $artist, array $video): TrackSource
    {
        $source = TrackSource::where('track_id', $track->id)->where('type', 'youtube')->first();
        if ($source) {
            return $source;
        }

        $source = new TrackSource();
        $source->track_id = $track->id;
        $source->type = 'youtube';
        $source->external_id = $video['id'];
        $source->url = 'https://youtube.com/watch?v=' . $video['id'];
        $source->duration_ms = isset($video['duration']) ? $video['duration'] * 1000 : $track->duration_ms;
        if (!empty($video['channel_id'])) {
            $source->site_id = $this->youtubeSite($artist, $video['channel_id'])->id;
        }
        $source->save();
        return $source;
    }

    // ------------------------------------------------------------------------ SoundCloud

    /**
     * The artist for a SoundCloud user: the one already linked to that user, else $attachTo,
     * else one whose page already links to that SoundCloud profile, else a new artist.
     *
     * With $follow the user's id is stored on the artist, and music:updateartists checks
     * the user for new uploads and albums from then on.
     */
    public function soundcloudArtist(array $user, ?Artist $attachTo = null, bool $follow = true): Artist
    {
        $artist = Artist::where('soundcloud_id', $user['id'])->first()
            ?? $attachTo
            ?? $this->artistLinkedTo($user);

        if (!$artist) {
            $artist = new Artist();
            $artist->name = $user['name'];
            $artist->image_url = $user['image_url'] ?? '/images/profile-placeholder.png';
            $artist->save();
        }
        if ($follow && !$artist->soundcloud_id && !Artist::where('soundcloud_id', $user['id'])->exists()) {
            $artist->soundcloud_id = $user['id'];
        }
        if (!$artist->image_url && !empty($user['image_url'])) {
            $artist->image_url = $user['image_url'];
        }
        $artist->save();

        $this->soundcloudSite($artist, $user);
        return $artist;
    }

    /** The album that holds a SoundCloud user's loose uploads (keyed "user:<id>"). */
    public function soundcloudUploadsAlbum(Artist $artist, array $user, ?string $imageUrl = null): Album
    {
        return $this->soundcloudAlbum($artist, 'user:' . $user['id'], $user['name'], $imageUrl ?? ($user['image_url'] ?? null));
    }

    /** A SoundCloud album, EP, single or playlist (keyed "playlist:<id>"). */
    public function soundcloudPlaylistAlbum(Artist $artist, array $playlist, array $decision = []): Album
    {
        return $this->soundcloudAlbum($artist, 'playlist:' . $playlist['id'], $playlist['title'],
            $playlist['image_url'] ?? null, $playlist['release_date'] ?? null, $decision);
    }

    public function soundcloudAlbum(Artist $artist, string $soundcloudId, string $name, ?string $imageUrl = null,
                                    ?string $releaseDate = null, array $decision = []): Album
    {
        $album = Album::where('soundcloud_id', $soundcloudId)->first() ?? new Album();
        if (!$album->exists) {
            $album->name = $name;
            $album->total_tracks = 0; // fixData() counts them once the tracks are in
            $album->soundcloud_id = $soundcloudId;
            $album->image_url = $imageUrl;
            $album->release_date = $releaseDate;
            $this->stamp($album, $decision);
            $album->save();
        }
        $this->link('artist_albums', ['artist_id' => $artist->id, 'album_id' => $album->id]);
        return $album;
    }

    /**
     * Add a SoundCloud track to an album, or attach it to the catalogue's own copy of the
     * same recording (same ISRC, or same title and length by the same artist) so a piece
     * that is also on Spotify or YouTube isn't scheduled twice.
     *
     * A new track starts unpublished and waiting to be listened to, like youtubeTrack().
     * With $trusted it is published straight away and the analysis is only information.
     * Check $track->wasRecentlyCreated to tell a new track from an existing one.
     */
    public function soundcloudTrack(Artist $artist, Album $album, array $upload, int $trackNumber = 0, bool $trusted = false): Track
    {
        $existing = TrackSource::where('type', 'soundcloud')->where('external_id', $upload['id'])->first();
        if ($existing) {
            return Track::findOrFail($existing->track_id);
        }

        $same = $this->sameRecording($artist, $upload);
        if ($same) {
            $this->soundcloudSource($same, $artist, $upload);
            return $same;
        }

        $track = new Track();
        $track->name = $upload['title'];
        $track->disc_number = 1;
        $track->track_number = $trackNumber;
        $track->duration_ms = $upload['duration_ms'];
        $track->isrc = $upload['isrc'] ?? null;
        $track->release_date = !empty($upload['created_at']) ? substr($upload['created_at'], 0, 10) : null;
        $track->album_id = $album->id;
        $track->artist_id = $artist->id;
        $track->is_usable = $trusted;
        $track->save();

        $this->linkTrack($artist, $album, $track);
        $this->soundcloudSource($track, $artist, $upload);
        if (!$trusted) {
            $this->markPending($track);
        }
        return $track;
    }

    /**
     * Attach a SoundCloud upload as a source of the track. A track keeps the source it has,
     * unless that one was only a guess (an old search match flagged "notaperfectmatch").
     */
    public function soundcloudSource(Track $track, Artist $artist, array $upload): TrackSource
    {
        $source = TrackSource::where('track_id', $track->id)->where('type', 'soundcloud')->first();
        if ($source && $source->external_id3 !== self::GUESSED) {
            return $source;
        }

        $source = $source ?? new TrackSource();
        $source->track_id = $track->id;
        $source->type = 'soundcloud';
        $source->external_id = $upload['id'];
        $source->external_id2 = $upload['channel_id'] ?? null;
        $source->external_id3 = null;
        $source->url = $upload['url'] ?: SoundCloudClient::trackUrl($upload['id']);
        $source->duration_ms = $upload['duration_ms'];
        $site = !empty($upload['channel_id'])
            ? ArtistSite::where('type', 'soundcloud')->where('external_id', $upload['channel_id'])->first()
            : null;
        $source->site_id = $site ? $site->id : null;
        $source->save();
        return $source;
    }

    /** Record that a SoundCloud profile belongs to an artist. */
    public function soundcloudSite(Artist $artist, array $user): ArtistSite
    {
        $site = ArtistSite::where('type', 'soundcloud')->where('external_id', $user['id'])->first()
            ?? ArtistSite::where('type', 'soundcloud')->where('artist_id', $artist->id)->get()
                ->first(fn (ArtistSite $s) => self::sameProfile($s->url, $user['url']));
        if (!$site) {
            $site = new ArtistSite();
            $site->artist_id = $artist->id;
            $site->type = 'soundcloud';
            $site->url = $user['url'];
        }
        $site->external_id = $user['id'];
        $site->save();
        return $site;
    }

    // -------------------------------------------------------------------------- analysis

    /**
     * Store a track's analysis and audio features, and (for crawled tracks) publish or
     * hold the track according to the verdict.
     *
     * Audio features are Spotify's when $spotifyFeatures is given, otherwise the analyzer's.
     * Features already in track_data from Spotify are never overwritten by local ones.
     *
     * @param  string[]  $titles  track and album titles, for keyword tags
     */
    public function record(Track $track, AnalysisResult $result, ?array $spotifyFeatures = null, array $titles = []): void
    {
        if ($spotifyFeatures) {
            $this->storeFeatures($track, $spotifyFeatures, 'spotify', null);
        }
        if (!$result->ok()) {
            return;
        }

        $analysis = TrackAnalysis::find($track->id) ?? new TrackAnalysis(['track_id' => $track->id]);
        $gated = (bool) $analysis->gated;
        $source = $this->listenableSource($track);

        $analysis->fill([
            'verdict' => $result->verdict(),
            'style' => $result->style(),
            'reason' => $result->reason() ? mb_substr($result->reason(), 0, 250) : null,
            'piano' => $result->score('piano'),
            'vocals' => $result->score('vocals'),
            'speech' => $result->score('speech'),
            'other_instruments' => $result->score('other_instruments'),
            'tempo_confidence' => $result->extended('tempo_confidence'),
            'key_confidence' => $result->extended('key_confidence'),
            'dynamic_range_db' => $result->extended('dynamic_range_db'),
            'note_density' => $result->extended('note_density'),
            'features_source' => $result->featuresSource(),
            'analyzer_version' => $result->analyzerVersion(),
            'analyzed_source' => $source ? self::sourceLabel($source) : null,
            'raw' => json_encode($result->data),
        ])->save();

        $existing = TrackData::find($track->id);
        if (!$spotifyFeatures && (!$existing || $existing->source !== 'spotify')) {
            $this->storeFeatures($track, $result->features(), 'local', $result->analyzerVersion());
        }

        // Only tracks a crawler added are published or held by the verdict. For tracks a
        // person added, the analysis is information and nothing else changes.
        if ($gated && $analysis->reviewed_at === null) {
            $track->is_usable = $this->gate->publishes($result);
            $track->save();
            $this->tag($track, $result, $titles);
        }
    }

    public function storeFeatures(Track $track, array $features, string $source, ?string $version): void
    {
        $data = TrackData::find($track->id) ?? new TrackData(['track_id' => $track->id]);
        $columns = array_diff($data->getFillable(), ['track_id']);
        $data->fill(array_intersect_key($features, array_flip($columns)));
        $data->source = $source;
        $data->analyzer_version = $version;
        $data->save();
    }

    /**
     * Tag a crawled track: its style (solo or instrumental) from the audio, and christmas /
     * sacred / classical from the titles. Track tags take precedence over the artist's.
     */
    public function tag(Track $track, AnalysisResult $result, array $titles = []): void
    {
        $tags = $this->gate->keywordTags($track->name, ...$titles);
        if (in_array($result->style(), ['solo', 'instrumental'])) {
            $tags[] = $result->style();
        }
        foreach (array_unique($tags) as $tag) {
            $this->link('track_tags', ['track_id' => $track->id, 'tag' => $tag]);
        }
    }

    public function tagArtist(Artist $artist, string $tag): void
    {
        $this->link('artist_tags', ['artist_id' => $artist->id, 'tag' => $tag]);
    }

    /** Flag a crawled track as waiting to be listened to. */
    public function markPending(Track $track): void
    {
        if (!TrackAnalysis::find($track->id)) {
            TrackAnalysis::create(['track_id' => $track->id, 'verdict' => TrackAnalysis::PENDING, 'gated' => true]);
        }
    }

    // --------------------------------------------------------------------------- helpers

    /**
     * The source a track is listened to and played from: its YouTube video if it has one,
     * otherwise its SoundCloud upload. Must agree with the schedule query in
     * Settings::generateSql().
     */
    public static function listenableSource(Track $track): ?TrackSource
    {
        return TrackSource::where('track_id', $track->id)->where('type', 'youtube')->first()
            ?? TrackSource::where('track_id', $track->id)->where('type', 'soundcloud')
                ->where(fn ($q) => $q->whereNull('external_id3')->orWhere('external_id3', '!=', self::GUESSED))
                ->first();
    }

    /** The URL the analyzer downloads for a source. */
    public static function listenUrl(TrackSource $source): string
    {
        return $source->type === 'soundcloud'
            ? SoundCloudClient::trackUrl($source->external_id)
            : YouTubeClient::watchUrl($source->external_id);
    }

    /** How track_analysis.analyzed_source names a source: the video id, or "soundcloud:<id>". */
    public static function sourceLabel(TrackSource $source): string
    {
        return $source->type === 'youtube' ? $source->external_id : $source->type . ':' . $source->external_id;
    }

    /**
     * The catalogue's track for the same recording as a SoundCloud upload: same ISRC, or by
     * the same artist with the same title and (within a few seconds) the same length.
     */
    private function sameRecording(Artist $artist, array $upload): ?Track
    {
        if (!empty($upload['isrc'])) {
            $track = Track::where('isrc', $upload['isrc'])->first();
            if ($track) {
                return $track;
            }
        }

        $title = SpotifyCatalog::normalize(TrackAnalyzer::cleanTitle($upload['title'], $artist->name));
        if ($title === '') {
            return null;
        }
        $tolerance = (int) config('analyzer.soundcloud.match_tolerance_ms', 4000);
        $candidates = Track::whereIn('id', DB::table('artist_tracks')->where('artist_id', $artist->id)->select('track_id'))
            ->whereBetween('duration_ms', [$upload['duration_ms'] - $tolerance, $upload['duration_ms'] + $tolerance])
            ->get();
        foreach ($candidates as $candidate) {
            if (SpotifyCatalog::normalize(TrackAnalyzer::cleanTitle($candidate->name, $artist->name)) === $title) {
                return $candidate;
            }
        }
        return null;
    }

    /** An artist whose page already links to this SoundCloud profile. */
    private function artistLinkedTo(array $user): ?Artist
    {
        $site = ArtistSite::where('type', 'soundcloud')->where('external_id', $user['id'])->first();
        if (!$site && !empty($user['permalink'])) {
            $site = ArtistSite::where('type', 'soundcloud')->where('url', 'like', '%' . $user['permalink'] . '%')->get()
                ->first(fn (ArtistSite $s) => self::sameProfile($s->url, $user['url']));
        }
        return $site ? Artist::find($site->artist_id) : null;
    }

    /** "http://www.soundcloud.com/Name/" and "https://soundcloud.com/name" are the same profile. */
    public static function sameProfile(?string $a, ?string $b): bool
    {
        $clean = fn (?string $url) => rtrim(preg_replace('#^(https?://)?((www|m)\.)?#i', '', strtolower(trim((string) $url))), '/');
        return $clean($a) !== '' && $clean($a) === $clean($b);
    }

    /** Record that a YouTube channel belongs to an artist. */
    public function youtubeSite(Artist $artist, string $channelId): ArtistSite
    {
        $site = ArtistSite::where('type', 'youtube')->where('external_id', $channelId)->first();
        if (!$site) {
            $site = new ArtistSite();
            $site->artist_id = $artist->id;
            $site->type = 'youtube';
            $site->external_id = $channelId;
            $site->url = 'https://www.youtube.com/channel/' . $channelId;
            $site->save();
        }
        return $site;
    }

    private function linkTrack(Artist $artist, Album $album, Track $track): void
    {
        $this->link('artist_tracks', ['artist_id' => $artist->id, 'track_id' => $track->id]);
        $this->link('album_tracks', ['album_id' => $album->id, 'track_id' => $track->id]);
    }

    private function stamp(Album $album, array $decision): void
    {
        if ($decision) {
            $album->gate_verdict = $decision['verdict'];
            $album->gate_reason = isset($decision['reason']) ? mb_substr($decision['reason'], 0, 250) : null;
            $album->is_usable = $decision['verdict'] !== 'reject';
        }
    }

    /** Insert a row into a link table unless it's already there. */
    private function link(string $table, array $keys): void
    {
        if (!DB::table($table)->where($keys)->exists()) {
            DB::table($table)->insert($keys + ['created_at' => now(), 'updated_at' => now()]);
        }
    }
}
