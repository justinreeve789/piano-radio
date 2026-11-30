<?php

namespace Tests\Support;

use App\Services\Crawl\YouTubeClient;

/**
 * An in-memory YouTube: tests fill in what a search, channel or playlist returns.
 */
class FakeYouTube extends YouTubeClient
{
    public array $searches = [];   // query => videos
    public array $channels = [];   // channel id => ['name' => ..., 'videos' => [...]]
    public array $playlists = [];  // playlist id => ['title' => ..., 'channel_id' => ..., 'videos' => [...]]
    public array $uploads = [];    // "artist|title" => video (what findTrack returns)

    public static function video(string $id, string $title = 'A Piece', int $seconds = 200, ?string $channelId = null, ?string $channel = null): array
    {
        return ['id' => $id, 'title' => $title, 'duration' => $seconds, 'channel' => $channel,
                'channel_id' => $channelId, 'description' => ''];
    }

    public function search(string $query, int $limit = 25): array
    {
        return $this->searches[$query] ?? [];
    }

    public function channel(string $channelId, int $limit = 60): ?array
    {
        if (!isset($this->channels[$channelId])) {
            return null;
        }
        return ['id' => $channelId, 'image_url' => 'https://yt3.example/avatar.jpg'] + $this->channels[$channelId];
    }

    public function channelPlaylists(string $channelId, int $limit = 100): array
    {
        $listed = [];
        foreach ($this->playlists as $id => $playlist) {
            if (($playlist['channel_id'] ?? null) === $channelId) {
                $listed[] = ['id' => $id, 'title' => $playlist['title']];
            }
        }
        return $listed;
    }

    public function playlist(string $playlistId, int $limit = 200): ?array
    {
        return isset($this->playlists[$playlistId])
            ? ['id' => $playlistId, 'title' => $this->playlists[$playlistId]['title'], 'videos' => $this->playlists[$playlistId]['videos']]
            : null;
    }

    public function findTrack(string $artist, string $title, int $durationMs): ?array
    {
        return $this->uploads[$artist . '|' . $title] ?? null;
    }
}
