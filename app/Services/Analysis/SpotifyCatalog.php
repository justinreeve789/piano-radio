<?php

namespace App\Services\Analysis;

use Illuminate\Support\Facades\Cache;
use SpotifyWebAPI\Session;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;

/**
 * The parts of Spotify's Web API this app still relies on.
 *
 * Signs in lazily (nothing here touches the network until a method is called) and copes
 * with the audio-features endpoint being closed: Spotify shut it to most apps on
 * 27 November 2024, and a closed endpoint answers 403. When that happens it is remembered,
 * so the app stops asking and analyses locally instead.
 */
class SpotifyCatalog
{
    private const UNAVAILABLE_KEY = 'spotify.audio_features.unavailable';

    private ?SpotifyWebAPI $api = null;

    public function audioFeaturesAvailable(): bool
    {
        return config('analyzer.spotify.audio_features') && !Cache::has(self::UNAVAILABLE_KEY);
    }

    /**
     * Spotify's audio features for a track, or null when Spotify has none or won't say.
     */
    public function audioFeatures(string $spotifyId): ?array
    {
        if (!$this->audioFeaturesAvailable()) {
            return null;
        }

        try {
            $features = $this->api()->getAudioFeatures($spotifyId);
        } catch (SpotifyWebAPIException $e) {
            if (in_array($e->getCode(), [401, 403, 410])) {
                // Closed to this app. Don't ask again for a while.
                Cache::put(self::UNAVAILABLE_KEY, true, now()->addDays(config('analyzer.spotify.retry_after_days')));
            }
            return null;
        } catch (\Throwable $e) {
            return null;
        }

        $features = (array) $features;
        // Spotify returns an object of nulls for tracks it hasn't analysed.
        return isset($features['tempo'], $features['energy']) ? $features : null;
    }

    /**
     * The Spotify artist whose name matches exactly (ignoring case, accents and punctuation).
     */
    public function findArtist(string $name): ?object
    {
        $results = $this->attempt(fn () => $this->api()->search($name, 'artist', ['limit' => 10]));
        foreach ($results->artists->items ?? [] as $artist) {
            if (self::normalize($artist->name) === self::normalize($name)) {
                return $artist;
            }
        }
        return null;
    }

    public function artist(string $spotifyId): ?object
    {
        return $this->attempt(fn () => $this->api()->getArtist($spotifyId));
    }

    /**
     * Every album and single by an artist, across all pages.
     *
     * @return object[]
     */
    public function artistAlbums(string $spotifyId): array
    {
        $albums = [];
        $offset = 0;
        do {
            $page = $this->attempt(fn () => $this->api()->getArtistAlbums($spotifyId, [
                'include_groups' => 'album,single', 'limit' => 50, 'offset' => $offset,
            ]));
            $items = $page->items ?? [];
            $albums = array_merge($albums, $items);
            $offset += 50;
        } while (count($items) === 50 && !empty($page->next) && $offset < 1000);

        return $albums;
    }

    /**
     * @return object[]
     */
    public function albumTracks(string $spotifyId): array
    {
        $tracks = [];
        $offset = 0;
        do {
            $page = $this->attempt(fn () => $this->api()->getAlbumTracks($spotifyId, ['limit' => 50, 'offset' => $offset]));
            $items = $page->items ?? [];
            $tracks = array_merge($tracks, $items);
            $offset += 50;
        } while (count($items) === 50 && !empty($page->next) && $offset < 500);

        return $tracks;
    }

    /**
     * The Spotify track matching a title by an artist, with a length within the tolerance.
     */
    public function findTrack(string $artistName, string $title, int $durationMs): ?object
    {
        $query = 'track:"' . str_replace('"', '', $title) . '" artist:"' . str_replace('"', '', $artistName) . '"';
        $results = $this->attempt(fn () => $this->api()->search($query, 'track', ['limit' => 10]));

        foreach ($results->tracks->items ?? [] as $track) {
            $sameArtist = false;
            foreach ($track->artists ?? [] as $artist) {
                $sameArtist = $sameArtist || self::normalize($artist->name) === self::normalize($artistName);
            }
            if ($sameArtist
                && self::normalize($track->name) === self::normalize($title)
                && abs($track->duration_ms - $durationMs) <= config('analyzer.spotify.duration_tolerance_ms')) {
                return $track;
            }
        }
        return null;
    }

    /**
     * Lower-case, unaccented, letters and digits only: "Yann Tiersen" === "yann  tiërsen!".
     */
    public static function normalize(string $text): string
    {
        $letters = preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $ascii = $ascii === false ? '' : preg_replace('/[^a-z0-9]+/', '', strtolower($ascii));

        // Unaccenting only works for Latin script. A name in another script would lose its
        // letters (and every such name would then look the same), so those are kept as written.
        return strlen($ascii) >= mb_strlen($letters) ? $ascii : $letters;
    }

    /** Run an API call, treating any failure as "nothing found". */
    private function attempt(callable $call): mixed
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function api(): SpotifyWebAPI
    {
        if ($this->api === null) {
            $session = new Session(getenv('SPOTIFY_CLIENT_ID'), getenv('SPOTIFY_CLIENT_SECRET'));
            $session->requestCredentialsToken();
            $api = new SpotifyWebAPI(['auto_retry' => true]);
            $api->setAccessToken($session->getAccessToken());
            $this->api = $api;
        }
        return $this->api;
    }
}
