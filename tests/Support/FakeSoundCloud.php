<?php

namespace Tests\Support;

use App\Services\Crawl\SoundCloudClient;

/**
 * An in-memory SoundCloud: tests fill in its users, playlists and tracks.
 */
class FakeSoundCloud extends SoundCloudClient
{
    public array $users = [];      // user id => user (see user())
    public array $uploads = [];    // user id => tracks, newest first
    public array $playlists = [];  // playlist id => playlist with 'tracks'
    public array $links = [];      // soundcloud.com URL => ['kind' => ..., ...] (what resolve() returns)
    public array $found = [];      // "artist|title" => track (what findTrack returns)

    public static function makeUser(string $id, string $name = 'Ada Keys'): array
    {
        $slug = strtolower(str_replace(' ', '-', $name));
        return ['id' => $id, 'name' => $name, 'permalink' => $slug, 'url' => 'https://soundcloud.com/' . $slug,
                'image_url' => 'https://i1.sndcdn.com/avatars-' . $id . '-t500x500.jpg'];
    }

    public static function makeTrack(string $id, string $title = 'A Piece', int $seconds = 200, string $userId = '1001',
                                 ?string $unplayable = null, array $extra = []): array
    {
        return array_merge([
            'id' => $id, 'title' => $title, 'duration' => $seconds, 'duration_ms' => $seconds * 1000,
            'channel' => 'Ada Keys', 'channel_id' => $userId, 'description' => '',
            'url' => 'https://soundcloud.com/ada-keys/' . $id, 'image_url' => 'https://i1.sndcdn.com/artworks-' . $id . '-t500x500.jpg',
            'isrc' => null, 'genre' => 'Piano', 'created_at' => '2026-05-01T10:00:00Z',
            'unplayable_reason' => $unplayable, 'playable' => $unplayable === null,
        ], $extra);
    }

    public static function makePlaylist(string $id, string $title, array $tracks, string $userId = '1001', bool $isAlbum = true): array
    {
        return ['id' => $id, 'title' => $title, 'is_album' => $isAlbum, 'url' => 'https://soundcloud.com/ada-keys/sets/' . $id,
                'image_url' => 'https://i1.sndcdn.com/artworks-set' . $id . '-t500x500.jpg', 'release_date' => '2026-04-01',
                'user_id' => $userId, 'track_count' => count($tracks), 'last_modified' => '2026-04-01T00:00:00Z',
                'tracks' => $tracks];
    }

    public function resolve(string $url): ?array
    {
        return $this->links[$url] ?? null;
    }

    public function user(string $userId): ?array
    {
        return $this->users[$userId] ?? null;
    }

    public function userTracks(string $userId, int $limit = 200): array
    {
        return array_slice($this->uploads[$userId] ?? [], 0, $limit);
    }

    public function userPlaylists(string $userId, int $limit = 100): array
    {
        $listed = [];
        foreach ($this->playlists as $playlist) {
            if ($playlist['user_id'] === $userId) {
                unset($playlist['tracks']);
                $listed[] = $playlist;
            }
        }
        return $listed;
    }

    public function playlist(string $playlistId): ?array
    {
        return $this->playlists[$playlistId] ?? null;
    }

    public function search(string $query, int $limit = 20): array
    {
        return [];
    }

    public function findTrack(string $artist, string $title, int $durationMs): ?array
    {
        return $this->found[$artist . '|' . $title] ?? null;
    }
}
