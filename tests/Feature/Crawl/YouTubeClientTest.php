<?php

namespace Tests\Feature\Crawl;

use App\Services\Crawl\YouTubeClient;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class YouTubeClientTest extends TestCase
{
    private function entry(string $id, string $title, ?int $duration, array $extra = []): array
    {
        return $extra + ['id' => $id, 'title' => $title, 'duration' => $duration, 'ie_key' => 'Youtube',
                         'channel' => null, 'channel_id' => null, 'description' => null, 'live_status' => null];
    }

    private function fakeListing(array $data): void
    {
        Process::fake(fn () => Process::result(json_encode($data)));
    }

    public function testSearchUsesYtDlpWithoutDownloadingAnything(): void
    {
        config(['analyzer.ytdlp' => '/usr/local/bin/yt-dlp']);
        $this->fakeListing(['entries' => [
            $this->entry('aaaaaaaaaaa', 'Morning Light', 201, ['channel' => 'Dana Hart', 'channel_id' => 'UCdana', 'description' => 'Original piece']),
            $this->entry('PLxyz', 'A playlist result', null, ['ie_key' => 'YoutubeTab']),
            $this->entry('bbbbbbbbbbb', 'Live now', null, ['live_status' => 'is_live']),
        ]]);

        $videos = (new YouTubeClient())->search('solo piano; rm -rf /', 3);

        $this->assertSame([['id' => 'aaaaaaaaaaa', 'title' => 'Morning Light', 'duration' => 201, 'channel' => 'Dana Hart',
                            'channel_id' => 'UCdana', 'description' => 'Original piece']], $videos);
        Process::assertRan(fn (PendingProcess $process) => $process->command === [
            '/usr/local/bin/yt-dlp', '--dump-single-json', '--flat-playlist', '--no-warnings', '--playlist-end', '3',
            'ytsearch3:solo piano; rm -rf /', // passed as one argument, never through a shell
        ]);
    }

    public function testChannelListingGivesNameAvatarAndVideos(): void
    {
        $this->fakeListing([
            'channel' => 'Elan Voss - Topic',
            'thumbnails' => [
                ['id' => '0', 'url' => 'https://yt3.example/banner.jpg', 'width' => 1060, 'height' => 175],
                ['id' => 'avatar_uncropped', 'url' => 'https://yt3.example/avatar.jpg'],
            ],
            'entries' => [$this->entry('aaaaaaaaaaa', 'Water', 200)],
        ]);

        $channel = (new YouTubeClient())->channel('UCelan');

        $this->assertSame('Elan Voss', $channel['name']);
        $this->assertSame('https://yt3.example/avatar.jpg', $channel['image_url']);
        $this->assertSame('UCelan', $channel['videos'][0]['channel_id']);
        $this->assertSame('Elan Voss - Topic', $channel['videos'][0]['channel']);
    }

    public function testAnUnreadableChannelIsNull(): void
    {
        Process::fake(fn () => Process::result('', 'ERROR: This channel does not exist', 1));
        $this->assertNull((new YouTubeClient())->channel('UCgone'));
        $this->assertSame([], (new YouTubeClient())->search('anything'));
        $this->assertNull((new YouTubeClient())->playlist('PLgone'));
    }

    public function testFindTrackNeedsArtistTitleAndLengthToMatchAndPrefersTheLabelsUpload(): void
    {
        $this->fakeListing(['entries' => [
            $this->entry('cover000001', 'Nuvole Bianche (Einaudi) piano cover', 357, ['channel' => 'Some Student']),
            $this->entry('wronglen001', 'Ludovico Einaudi - Nuvole Bianche (Live)', 420, ['channel' => 'Ludovico Einaudi']),
            $this->entry('other000001', 'Ludovico Einaudi - Una Mattina', 357, ['channel' => 'Ludovico Einaudi']),
            $this->entry('official001', 'Ludovico Einaudi - Nuvole Bianche', 358, ['channel' => 'Ludovico Einaudi']),
            $this->entry('topic000001', 'Nuvole Bianche', 357, ['channel' => 'Ludovico Einaudi - Topic']),
        ]]);

        $video = (new YouTubeClient())->findTrack('Ludovico Einaudi', 'Nuvole Bianche', 357000);
        $this->assertSame('topic000001', $video['id']);
    }

    public function testFindTrackReturnsNullWhenNothingFits(): void
    {
        $this->fakeListing(['entries' => [
            $this->entry('cover000001', 'Nuvole Bianche piano cover', 357, ['channel' => 'Some Student']),
        ]]);
        $this->assertNull((new YouTubeClient())->findTrack('Ludovico Einaudi', 'Nuvole Bianche', 357000));
    }
}
