<?php

namespace Tests\Support;

use App\Services\Analysis\SpotifyCatalog;

/**
 * An in-memory Spotify. `$open` says whether the audio-features endpoint still answers.
 */
class FakeSpotify extends SpotifyCatalog
{
    public bool $open = false;
    public array $features = [];   // track spotify id => features
    public array $artists = [];    // name => artist object
    public array $albums = [];     // artist spotify id => album objects
    public array $tracks = [];     // album spotify id => track objects
    public array $matches = [];    // "artist|title" => track object
    public array $asked = [];      // spotify ids audio features were requested for

    public static function album(string $id, string $name, int $tracks = 4): object
    {
        return (object) ['id' => $id, 'name' => $name, 'total_tracks' => $tracks, 'release_date' => '2026-10-01',
                         'images' => [(object) ['url' => "https://i.scdn.example/{$id}.jpg"]]];
    }

    public static function track(string $id, string $name, int $number = 1, int $durationMs = 200000): object
    {
        return (object) ['id' => $id, 'name' => $name, 'disc_number' => 1, 'track_number' => $number,
                         'duration_ms' => $durationMs, 'external_ids' => (object) ['isrc' => 'ISRC' . $id]];
    }

    public function audioFeaturesAvailable(): bool
    {
        return $this->open;
    }

    public function audioFeatures(string $spotifyId): ?array
    {
        $this->asked[] = $spotifyId;
        return $this->open ? ($this->features[$spotifyId] ?? null) : null;
    }

    public function findArtist(string $name): ?object
    {
        return $this->artists[$name] ?? null;
    }

    public function artistAlbums(string $spotifyId): array
    {
        return $this->albums[$spotifyId] ?? [];
    }

    public function albumTracks(string $spotifyId): array
    {
        return $this->tracks[$spotifyId] ?? [];
    }

    public function findTrack(string $artistName, string $title, int $durationMs): ?object
    {
        return $this->matches[$artistName . '|' . $title] ?? null;
    }
}
