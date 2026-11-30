<?php

namespace App\Services\Crawl;

use App\Models\Album;
use App\Models\Artist;
use App\Models\ArtistSite;
use App\Models\DiscoveryCandidate;
use App\Services\Analysis\AudioAnalyzer;
use App\Services\Analysis\SpotifyCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Finds piano artists on YouTube that aren't in the catalogue, and adds the ones that pass.
 *
 * Two steps, so the cheap one can run often and the expensive one is rationed:
 *   search()    runs the configured searches and queues channels we haven't seen.
 *   evaluate()  listens to a sample of one queued channel and accepts, holds or rejects it.
 *
 * An accepted channel is looked up on Spotify first. If Spotify has the artist and their
 * albums pass the same checks, the Spotify catalogue is imported (proper albums, track
 * names and numbering). Otherwise the channel's uploads are imported directly.
 */
class ArtistDiscovery
{
    /** @var callable(string): void */
    private $log;

    public function __construct(
        private YouTubeClient $youtube,
        private SpotifyCatalog $spotify,
        private AudioAnalyzer $analyzer,
        private ContentGate $gate,
        private CatalogImporter $importer,
        private ArtistUpdater $updater,
    ) {
        $this->log = fn (string $line) => null;
    }

    public function logTo(callable $log): static
    {
        $this->log = $log;
        $this->updater->logTo($log);
        return $this;
    }

    /**
     * Queue channels found by the searches. Returns how many were new.
     *
     * @param  string[]|null  $queries  defaults to config analyzer.discovery.queries
     */
    public function search(?array $queries = null): int
    {
        $found = 0;
        foreach ($queries ?: config('analyzer.discovery.queries') as $query) {
            foreach ($this->youtube->search($query, config('analyzer.discovery.results_per_query')) as $video) {
                if (empty($video['channel_id']) || empty($video['channel']) || !$this->gate->isTrackLike($video)) {
                    continue;
                }
                if ($this->known($video['channel_id'])) {
                    continue;
                }
                DiscoveryCandidate::create([
                    'youtube_channel_id' => $video['channel_id'],
                    'name' => YouTubeClient::artistName($video['channel']),
                    'found_via' => mb_substr($query, 0, 250),
                    'status' => DiscoveryCandidate::PENDING,
                ]);
                $found++;
            }
        }
        return $found;
    }

    /**
     * Listen to a sample of the channel and decide. With $dryRun the decision is reported
     * and the candidate is left queued.
     */
    public function evaluate(DiscoveryCandidate $candidate, bool $dryRun = false): DiscoveryCandidate
    {
        $channel = $this->youtube->channel($candidate->youtube_channel_id, config('analyzer.discovery.channel_scan'));
        if (!$channel) {
            return $this->close($candidate, DiscoveryCandidate::ERROR, 'the channel could not be read', $dryRun);
        }

        $videos = array_values(array_filter($channel['videos'], fn ($video) => $this->gate->isTrackLike($video)));
        if (count($videos) < config('analyzer.discovery.min_videos')) {
            return $this->close($candidate, DiscoveryCandidate::REJECTED,
                sprintf('only %d track-length video(s)', count($videos)), $dryRun);
        }

        // Someone we already have, under a channel we didn't know about.
        $existing = $this->artistNamed($channel['name']);
        if ($existing) {
            if (!$dryRun) {
                $this->importer->youtubeSite($existing, $channel['id']);
                $candidate->artist_id = $existing->id;
            }
            return $this->close($candidate, DiscoveryCandidate::ACCEPTED, 'already in the catalogue', $dryRun);
        }

        $sample = $this->gate->sample($videos);
        $results = $this->analyzer->analyzeMany(array_map(fn ($v) => YouTubeClient::watchUrl($v['id']), $sample));
        $decision = $this->gate->decide($results, config('analyzer.gate.min_accept_ratio_new_artist'));

        $candidate->samples = array_map(fn ($video) => ['id' => $video['id'], 'title' => $video['title']]
            + $results[YouTubeClient::watchUrl($video['id'])]->summary(), $sample);

        $status = [
            'accept' => DiscoveryCandidate::ACCEPTED,
            'review' => DiscoveryCandidate::REVIEW,
            'reject' => DiscoveryCandidate::REJECTED,
            'error' => DiscoveryCandidate::ERROR,
        ][$decision['verdict']];

        if ($status === DiscoveryCandidate::ACCEPTED && !$dryRun) {
            $candidate->artist_id = $this->add($channel, $videos, $decision['style'])->id;
        }
        return $this->close($candidate, $status, $decision['reason'], $dryRun);
    }

    /**
     * Add a held ("review") or rejected candidate anyway: a person has listened and said yes.
     * Every track is still analysed and published or held individually.
     */
    public function approve(DiscoveryCandidate $candidate): ?Artist
    {
        $channel = $this->youtube->channel($candidate->youtube_channel_id, config('analyzer.discovery.channel_scan'));
        if (!$channel) {
            return null;
        }
        $videos = array_values(array_filter($channel['videos'], fn ($video) => $this->gate->isTrackLike($video)));
        $artist = $this->add($channel, $videos, null);
        $candidate->artist_id = $artist->id;
        $this->close($candidate, DiscoveryCandidate::ACCEPTED, 'approved by hand', false);
        return $artist;
    }

    /**
     * Create the artist and import their music: from Spotify if it has them, else from YouTube.
     */
    private function add(array $channel, array $videos, ?string $style): Artist
    {
        $artist = $this->importer->youtubeArtist($channel);
        if (in_array($style, ['solo', 'instrumental'])) {
            $this->importer->tagArtist($artist, $style);
        }

        // Spotify first.
        $match = $this->spotify->findArtist($channel['name']);
        if ($match && !Artist::where('spotify_id', $match->id)->exists()) {
            $artist->spotify_id = $match->id;
            $artist->image_url = $match->images[0]->url ?? $artist->image_url;
            $artist->save();

            $imported = $this->updater->spotifyReleases($artist);
            if ($imported['published'] > 0) {
                ($this->log)(sprintf('  %s: imported from Spotify (%d albums, %d tracks published)',
                    $artist->name, $imported['albums'], $imported['published']));
                $artist->crawled_at = now();
                $artist->save();
                return $artist;
            }

            // Spotify's artist of that name isn't this pianist (or has nothing we could
            // verify). Undo the link and whatever was imported through it, then use YouTube.
            $this->unlinkSpotify($artist);
        }

        $album = $this->importer->uploadsAlbum($artist, $channel);
        $imported = $this->updater->importVideos($artist, $album, $videos, false,
            config('analyzer.discovery.max_tracks_per_new_artist'));
        ($this->log)(sprintf('  %s: imported from YouTube (%d tracks, %d published)',
            $artist->name, $imported['tracks'], $imported['published']));

        $artist->crawled_at = now();
        $artist->save();
        return $artist;
    }

    private function unlinkSpotify(Artist $artist): void
    {
        $albumIds = DB::table('artist_albums')
            ->join('albums', 'albums.id', '=', 'artist_albums.album_id')
            ->where('artist_albums.artist_id', $artist->id)
            ->whereNotNull('albums.spotify_id')
            ->pluck('albums.id');

        // Deleting a track removes its sources, analysis and features with it (foreign keys);
        // the link tables are cleared explicitly since not all of them cascade.
        $trackIds = DB::table('tracks')->whereIn('album_id', $albumIds)->pluck('id');
        foreach (['track_sources', 'track_analysis', 'track_data', 'track_tags', 'artist_tracks', 'album_tracks'] as $table) {
            DB::table($table)->whereIn('track_id', $trackIds)->delete();
        }
        DB::table('tracks')->whereIn('id', $trackIds)->delete();
        DB::table('artist_albums')->whereIn('album_id', $albumIds)->delete();
        Album::whereIn('id', $albumIds)->delete();

        $artist->spotify_id = null;
        $artist->save();
    }

    private function known(string $channelId): bool
    {
        return DiscoveryCandidate::where('youtube_channel_id', $channelId)->exists()
            || Artist::where('youtube_id', $channelId)->exists()
            || ArtistSite::where('type', 'youtube')->where('external_id', $channelId)->exists();
    }

    private function artistNamed(string $name): ?Artist
    {
        $wanted = SpotifyCatalog::normalize($name);
        // Narrow in SQL on the first word, then compare properly.
        $first = preg_split('/\s+/', trim($name))[0];
        foreach (Artist::where('name', 'like', $first . '%')->get() as $artist) {
            if (SpotifyCatalog::normalize($artist->name) === $wanted) {
                return $artist;
            }
        }
        return null;
    }

    private function close(DiscoveryCandidate $candidate, string $status, ?string $reason, bool $dryRun): DiscoveryCandidate
    {
        ($this->log)(sprintf('  %s: %s%s', $candidate->name, $status, $reason ? ' (' . $reason . ')' : ''));
        $candidate->status = $status;
        $candidate->reason = $reason ? mb_substr($reason, 0, 250) : null;
        $candidate->checked_at = now();
        if (!$dryRun) {
            $candidate->save();
        }
        return $candidate;
    }
}
