<?php

namespace App\Services\Crawl;

use App\Services\Analysis\SpotifyCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads SoundCloud users, albums, playlists and tracks through SoundCloud's web API
 * (api-v2.soundcloud.com, the API soundcloud.com itself uses).
 *
 * That API wants a client id. Set SOUNDCLOUD_CLIENT_ID, or leave it empty and the id the
 * SoundCloud website uses is read from its scripts (as yt-dlp does) and cached. When
 * SoundCloud rotates it, a 401 makes us read it again.
 *
 * Tracks come back as plain arrays with the same keys as YouTubeClient's videos, so
 * ContentGate can judge them the same way:
 *   ['id', 'title', 'duration' (seconds), 'duration_ms', 'channel' (uploader name),
 *    'channel_id' (uploader id), 'description', 'url', 'image_url', 'isrc', 'genre',
 *    'created_at', 'playable' (bool), 'unplayable_reason']
 *
 * "playable" is false for tracks the radio can't use: 30-second previews of label releases
 * (policy SNIP), tracks blocked in the server's country, private tracks and tracks whose
 * owner turned off embedding.
 */
class SoundCloudClient
{
    public const API = 'https://api-v2.soundcloud.com/';
    private const CACHE_KEY = 'soundcloud.client_id';
    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';

    private ?string $clientId = null;

    /**
     * The URL the analyzer downloads and the player embeds. It names the track by id, so it
     * keeps working when the uploader renames the track (its permalink changes, the id doesn't).
     */
    public static function trackUrl(string $trackId): string
    {
        return 'https://api.soundcloud.com/tracks/' . $trackId;
    }

    public static function isSoundCloudUrl(string $url): bool
    {
        return (bool) preg_match('#^(https?://)?((www|m|on)\.)?soundcloud\.com/#i', trim($url));
    }

    /**
     * What a soundcloud.com link points at.
     *
     * @return array{kind: string, user?: array, playlist?: array, track?: array}|null
     *         kind is user, playlist or track; null when SoundCloud doesn't know the link
     */
    public function resolve(string $url): ?array
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        // Short links from the share button redirect to the real one.
        if (preg_match('#^https?://on\.soundcloud\.com/#i', $url)) {
            $location = Http::withHeaders(['User-Agent' => self::USER_AGENT])->withoutRedirecting()->timeout(30)
                ->get($url)->header('Location');
            if (!$location) {
                return null;
            }
            $url = $location;
        }
        // Profile sub-pages ("/tracks", "/albums", "/sets", "/popular-tracks") are the profile.
        $url = preg_replace('#^(https?://(?:(?:www|m)\.)?soundcloud\.com/[^/?\#]+)/(tracks|albums|sets|popular-tracks|reposts)/?(?:[?\#].*)?$#i', '$1', $url);

        $data = $this->get('resolve', ['url' => $url]);
        return match ($data['kind'] ?? null) {
            'user' => ['kind' => 'user', 'user' => $this->userFrom($data)],
            'playlist', 'system-playlist' => ['kind' => 'playlist', 'playlist' => $this->playlistFrom($data)],
            'track' => ['kind' => 'track', 'track' => $this->trackFrom($data)],
            default => null,
        };
    }

    /**
     * @return array{id: string, name: string, permalink: string, url: string, image_url: ?string}|null
     */
    public function user(string $userId): ?array
    {
        $data = $this->get('users/' . $userId);
        return ($data['kind'] ?? null) === 'user' ? $this->userFrom($data) : null;
    }

    /**
     * A user's own uploads, newest first.
     *
     * @return array[] tracks
     */
    public function userTracks(string $userId, int $limit = 200): array
    {
        return array_map(fn ($t) => $this->trackFrom($t), $this->paged('users/' . $userId . '/tracks', $limit));
    }

    /**
     * A user's albums, EPs, singles and playlists, newest first, without their tracks
     * (playlist() fetches those).
     *
     * @return array[] ['id', 'title', 'is_album', 'url', 'image_url', 'release_date', 'user_id',
     *                  'track_count', 'last_modified']
     */
    public function userPlaylists(string $userId, int $limit = 100): array
    {
        $playlists = [];
        foreach ($this->paged('users/' . $userId . '/playlists', $limit) as $data) {
            $playlist = $this->playlistFrom($data, false);
            unset($playlist['tracks']);
            $playlists[] = $playlist;
        }
        return $playlists;
    }

    /**
     * An album or playlist with all of its tracks, in order.
     *
     * @return array{id: string, title: string, is_album: bool, url: string, image_url: ?string,
     *               release_date: ?string, user_id: string, track_count: int, tracks: array[]}|null
     */
    public function playlist(string $playlistId): ?array
    {
        $data = $this->get('playlists/' . $playlistId);
        return in_array($data['kind'] ?? null, ['playlist', 'system-playlist']) ? $this->playlistFrom($data) : null;
    }

    /**
     * @return array[] tracks
     */
    public function search(string $query, int $limit = 20): array
    {
        return array_map(fn ($t) => $this->trackFrom($t), $this->paged('search/tracks', $limit, ['q' => $query]));
    }

    /**
     * The upload that is this track: playable, the artist and title both appear, and the
     * length is within a few seconds of the track's. Like YouTubeClient::findTrack().
     */
    public function findTrack(string $artist, string $title, int $durationMs): ?array
    {
        $before = (int) (getenv('TOLERANCE_MILLISECONDS_BEFORE') ?: 4000);
        $after = (int) (getenv('TOLERANCE_MILLISECONDS_AFTER') ?: 6000);
        $wantedArtist = SpotifyCatalog::normalize($artist);
        $wantedTitle = SpotifyCatalog::normalize($title);
        if ($wantedArtist === '' || $wantedTitle === '') {
            return null;
        }

        foreach ($this->search($artist . ' ' . $title, 10) as $track) {
            if (!$track['playable']) {
                continue;
            }
            if ($durationMs < $track['duration_ms'] - $before || $durationMs > $track['duration_ms'] + $after) {
                continue;
            }
            $where = SpotifyCatalog::normalize($track['title'] . ' ' . $track['description']);
            $who = $where . SpotifyCatalog::normalize((string) $track['channel']);
            if (str_contains($who, $wantedArtist) && str_contains($where, $wantedTitle)) {
                return $track;
            }
        }
        return null;
    }

    // ------------------------------------------------------------------------ conversion

    private function userFrom(array $data): array
    {
        $avatar = $data['avatar_url'] ?? null;
        if ($avatar && str_contains($avatar, 'default_avatar')) {
            $avatar = null; // the grey placeholder
        }
        return [
            'id' => (string) $data['id'],
            'name' => trim((string) ($data['username'] ?? '')) ?: (string) ($data['permalink'] ?? $data['id']),
            'permalink' => (string) ($data['permalink'] ?? ''),
            'url' => (string) ($data['permalink_url'] ?? ''),
            'image_url' => self::largeImage($avatar),
        ];
    }

    private function playlistFrom(array $data, bool $withTracks = true): array
    {
        $tracks = [];
        if ($withTracks) {
            // A playlist lists only its first few tracks in full; the rest are bare ids.
            $entries = $data['tracks'] ?? [];
            $missing = array_column(array_filter($entries, fn ($t) => !isset($t['title'])), 'id');
            $full = [];
            foreach (array_chunk($missing, 50) as $ids) {
                foreach ($this->get('tracks', ['ids' => implode(',', $ids)]) ?? [] as $track) {
                    if (isset($track['id'])) {
                        $full[$track['id']] = $track;
                    }
                }
            }
            foreach ($entries as $entry) {
                $track = isset($entry['title']) ? $entry : ($full[$entry['id']] ?? null);
                if ($track) {
                    $tracks[] = $this->trackFrom($track);
                }
            }
        }

        $date = $data['release_date'] ?? $data['published_at'] ?? $data['display_date'] ?? $data['created_at'] ?? null;
        return [
            'id' => (string) $data['id'],
            'title' => trim((string) ($data['title'] ?? '')),
            'is_album' => (bool) ($data['is_album'] ?? false),
            'url' => (string) ($data['permalink_url'] ?? ''),
            'image_url' => self::largeImage($data['artwork_url'] ?? ($tracks[0]['image_url'] ?? null)),
            'release_date' => $date ? substr($date, 0, 10) : null,
            'user_id' => (string) ($data['user_id'] ?? $data['user']['id'] ?? ''),
            'track_count' => (int) ($data['track_count'] ?? count($tracks)),
            'last_modified' => $data['last_modified'] ?? null,
            'tracks' => $tracks,
        ];
    }

    private function trackFrom(array $data): array
    {
        $durationMs = (int) ($data['duration'] ?? 0);
        $reason = self::unplayableReason($data);
        return [
            'id' => (string) $data['id'],
            'title' => trim((string) ($data['title'] ?? '')),
            'duration' => (int) round($durationMs / 1000),
            'duration_ms' => $durationMs,
            'channel' => $data['user']['username'] ?? null,
            'channel_id' => isset($data['user_id']) || isset($data['user']['id'])
                ? (string) ($data['user_id'] ?? $data['user']['id']) : null,
            'description' => (string) ($data['description'] ?? ''),
            'url' => (string) ($data['permalink_url'] ?? self::trackUrl((string) $data['id'])),
            'image_url' => self::largeImage($data['artwork_url'] ?? null),
            'isrc' => $data['publisher_metadata']['isrc'] ?? null,
            'genre' => $data['genre'] ?? null,
            'created_at' => $data['created_at'] ?? null,
            'unplayable_reason' => $reason,
            'playable' => $reason === null,
        ];
    }

    /**
     * Why the radio can't play this track, or null if it can.
     */
    public static function unplayableReason(array $data): ?string
    {
        $policy = strtoupper((string) ($data['policy'] ?? 'ALLOW'));
        return match (true) {
            ($data['kind'] ?? 'track') !== 'track' => 'not a track',
            $policy === 'SNIP' => 'only a 30-second preview is public',
            $policy === 'BLOCK' => 'blocked in this country',
            ($data['streamable'] ?? true) === false => 'not streamable',
            ($data['sharing'] ?? 'public') !== 'public' => 'private',
            !in_array($data['embeddable_by'] ?? 'all', ['all', null], true) => 'embedding is turned off',
            !in_array($data['state'] ?? 'finished', ['finished', null], true) => 'still processing',
            default => null,
        };
    }

    /** SoundCloud image URLs end in -large.jpg (100 px); ask for 500 px instead. */
    public static function largeImage(?string $url): ?string
    {
        return $url ? preg_replace('/-large\.(jpg|png)$/', '-t500x500.$1', $url) : null;
    }

    // ------------------------------------------------------------------------------ http

    /**
     * GET an API path. Returns the decoded JSON, or null when SoundCloud says it doesn't exist.
     *
     * @throws \RuntimeException when SoundCloud can't be reached or refuses
     */
    protected function get(string $path, array $query = []): ?array
    {
        $url = str_starts_with($path, 'http') ? $path : self::API . $path;
        // A next_href carries its own query (offset, limit). Passing a query replaces the
        // URL's, so the two are merged.
        if (str_contains($url, '?')) {
            [$url, $own] = explode('?', $url, 2);
            parse_str($own, $ownQuery);
            $query = $query + $ownQuery;
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->request($url, $query + ['client_id' => $this->clientId()]);
            } catch (ConnectionException $e) {
                if ($attempt < 3) {
                    sleep($attempt);
                    continue;
                }
                throw new \RuntimeException('SoundCloud could not be reached: ' . $e->getMessage(), 0, $e);
            }

            if ($response->successful()) {
                return $response->json();
            }
            if ($response->status() === 404) {
                return null;
            }
            if (in_array($response->status(), [401, 403]) && $attempt === 1) {
                // The client id was rotated. Read the current one and try again once.
                $this->forgetClientId();
                continue;
            }
            if (($response->status() === 429 || $response->serverError()) && $attempt < 3) {
                sleep(5 * $attempt);
                continue;
            }
            throw new \RuntimeException(sprintf('SoundCloud answered %d for %s', $response->status(), $path));
        }
    }

    /**
     * Follow a listing's next_href until $limit items are collected.
     */
    protected function paged(string $path, int $limit, array $query = []): array
    {
        $items = [];
        $next = $path;
        $query += ['limit' => min(200, max(1, $limit)), 'linked_partitioning' => 1];
        while ($next && count($items) < $limit) {
            $page = $this->get($next, $query);
            if (!$page) {
                break;
            }
            foreach ($page['collection'] ?? [] as $item) {
                $items[] = $item;
            }
            $next = $page['next_href'] ?? null;
            $query = []; // next_href carries the query, except the client id
        }
        return array_slice($items, 0, $limit);
    }

    protected function request(string $url, array $query): Response
    {
        return Http::withHeaders(['User-Agent' => self::USER_AGENT, 'Accept' => 'application/json'])
            ->timeout(30)
            ->get($url, $query);
    }

    protected function clientId(): string
    {
        if ($this->clientId) {
            return $this->clientId;
        }
        $this->clientId = config('services.soundcloud.client_id')
            ?: Cache::get(self::CACHE_KEY)
            ?: $this->readClientId();
        return $this->clientId;
    }

    private function forgetClientId(): void
    {
        // A configured id that has stopped working is passed over from here on, too.
        config(['services.soundcloud.client_id' => null]);
        Cache::forget(self::CACHE_KEY);
        $this->clientId = $this->readClientId();
    }

    /**
     * The client id soundcloud.com's own scripts use.
     */
    protected function readClientId(): string
    {
        $headers = ['User-Agent' => self::USER_AGENT];
        try {
            $page = Http::withHeaders($headers)->timeout(30)->get('https://soundcloud.com/')->body();
            preg_match_all('/<script[^>]+src="([^"]+)"/', $page, $scripts);
            foreach (array_reverse($scripts[1]) as $src) {
                $script = Http::withHeaders($headers)->timeout(30)->get($src);
                if ($script->successful() && preg_match('/client_id\s*:\s*"([0-9a-zA-Z]{32})"/', $script->body(), $match)) {
                    Cache::put(self::CACHE_KEY, $match[1], now()->addDays(7));
                    return $match[1];
                }
            }
        } catch (ConnectionException $e) {
            throw new \RuntimeException('SoundCloud could not be reached: ' . $e->getMessage(), 0, $e);
        }
        throw new \RuntimeException('Could not read a client id from soundcloud.com. Set SOUNDCLOUD_CLIENT_ID.');
    }
}
