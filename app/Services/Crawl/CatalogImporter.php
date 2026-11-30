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
use Illuminate\Support\Facades\DB;

/**
 * Writes what the crawlers find into the catalogue: artists, albums, tracks, sources,
 * analyses and tags. No decisions are made here; see ContentGate for those.
 */
class CatalogImporter
{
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
        $source = TrackSource::where('track_id', $track->id)->where('type', 'youtube')->first();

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
            'analyzed_source' => $source ? $source->external_id : null,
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
