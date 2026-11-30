<?php

namespace App\Services\Crawl;

use App\Services\Analysis\SpotifyCatalog;
use Illuminate\Support\Facades\Process;

/**
 * Reads YouTube listings (search results, channels, playlists) through yt-dlp.
 *
 * Only listings: no audio or video is downloaded here. Videos come back as plain arrays:
 * ['id', 'title', 'duration' (seconds or null), 'channel', 'channel_id', 'description'].
 */
class YouTubeClient
{
    public static function watchUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v=' . $videoId;
    }

    /**
     * @return array[] videos
     */
    public function search(string $query, int $limit = 25): array
    {
        $data = $this->listing('ytsearch' . $limit . ':' . $query, $limit);
        return $this->videos($data['entries'] ?? []);
    }

    /**
     * A channel and its most recent uploads, or null if it can't be read.
     *
     * @return array{id: string, name: string, image_url: ?string, videos: array[]}|null
     */
    public function channel(string $channelId, int $limit = 60): ?array
    {
        $data = $this->listing('https://www.youtube.com/channel/' . $channelId . '/videos', $limit);
        if (!$data) {
            return null;
        }

        $name = $data['channel'] ?? $data['uploader'] ?? null;
        if (!$name) {
            return null;
        }

        $videos = $this->videos($data['entries'] ?? []);
        foreach ($videos as &$video) {
            // Entries in a channel listing don't repeat the channel.
            $video['channel'] = $video['channel'] ?? $name;
            $video['channel_id'] = $video['channel_id'] ?? $channelId;
        }

        return [
            'id' => $channelId,
            'name' => self::artistName($name),
            'image_url' => $this->avatar($data['thumbnails'] ?? []),
            'videos' => $videos,
        ];
    }

    /**
     * @return array[] ['id', 'title']
     */
    public function channelPlaylists(string $channelId, int $limit = 100): array
    {
        $data = $this->listing('https://www.youtube.com/channel/' . $channelId . '/playlists', $limit);
        $playlists = [];
        foreach ($data['entries'] ?? [] as $entry) {
            if (!empty($entry['id']) && !empty($entry['title'])) {
                $playlists[] = ['id' => $entry['id'], 'title' => $entry['title']];
            }
        }
        return $playlists;
    }

    /**
     * @return array{id: string, title: string, videos: array[]}|null
     */
    public function playlist(string $playlistId, int $limit = 200): ?array
    {
        $data = $this->listing('https://www.youtube.com/playlist?list=' . $playlistId, $limit);
        if (!$data || empty($data['title'])) {
            return null;
        }
        return ['id' => $playlistId, 'title' => $data['title'], 'videos' => $this->videos($data['entries'] ?? [])];
    }

    /**
     * The video that is this track: the artist and title both appear, and the length is
     * within a few seconds of the track's. Auto-generated "Topic" uploads (the label's own
     * audio) are preferred over everything else.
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

        $match = null;
        foreach ($this->search($artist . ' ' . $title, 6) as $video) {
            if ($video['duration'] === null) {
                continue;
            }
            $videoMs = $video['duration'] * 1000;
            if ($durationMs < $videoMs - $before || $durationMs > $videoMs + $after) {
                continue;
            }

            $where = SpotifyCatalog::normalize($video['title'] . ' ' . $video['description']);
            $who = $where . SpotifyCatalog::normalize((string) $video['channel']);
            if (!str_contains($who, $wantedArtist) || !str_contains($where, $wantedTitle)) {
                continue;
            }

            if (str_ends_with((string) $video['channel'], ' - Topic')) {
                return $video;
            }
            $match = $match ?? $video;
        }
        return $match;
    }

    /**
     * "Ludovico Einaudi - Topic" and "Ludovico Einaudi" are the same artist.
     */
    public static function artistName(string $channelName): string
    {
        return trim(preg_replace('/\s+-\s+Topic$/', '', $channelName));
    }

    private function listing(string $target, int $limit): ?array
    {
        $command = [config('analyzer.ytdlp'), '--dump-single-json', '--flat-playlist', '--no-warnings',
                    '--playlist-end', (string) $limit];
        if (config('analyzer.cookies')) {
            $command[] = '--cookies';
            $command[] = config('analyzer.cookies');
        }
        $command[] = $target;

        $process = Process::timeout(180)->run($command);
        $data = json_decode($process->output(), true);
        return is_array($data) ? $data : null;
    }

    private function videos(array $entries): array
    {
        $videos = [];
        foreach ($entries as $entry) {
            if (empty($entry['id']) || empty($entry['title']) || ($entry['ie_key'] ?? 'Youtube') !== 'Youtube') {
                continue;
            }
            if (in_array($entry['live_status'] ?? null, ['is_live', 'is_upcoming'])) {
                continue;
            }
            $videos[] = [
                'id' => $entry['id'],
                'title' => $entry['title'],
                'duration' => isset($entry['duration']) && is_numeric($entry['duration']) ? (int) round($entry['duration']) : null,
                'channel' => $entry['channel'] ?? $entry['uploader'] ?? null,
                'channel_id' => $entry['channel_id'] ?? null,
                'description' => (string) ($entry['description'] ?? ''),
            ];
        }
        return $videos;
    }

    /** The channel's profile picture, which yt-dlp lists among the banners. */
    private function avatar(array $thumbnails): ?string
    {
        $square = null;
        foreach ($thumbnails as $thumbnail) {
            if (empty($thumbnail['url'])) {
                continue;
            }
            if (str_contains((string) ($thumbnail['id'] ?? ''), 'avatar')) {
                return $thumbnail['url'];
            }
            if (isset($thumbnail['width'], $thumbnail['height']) && $thumbnail['width'] === $thumbnail['height']) {
                $square = $thumbnail['url'];
            }
        }
        return $square;
    }
}
