<?php

namespace Tests\Unit\Analysis;

use App\Services\Analysis\AnalysisResult;
use App\Services\Analysis\TrackAnalyzer;
use App\Services\Crawl\ContentGate;
use App\Services\Crawl\YouTubeClient;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakesAnalyzer;
use Tests\Support\FakeYouTube;
use Tests\TestCase;

class ContentGateTest extends TestCase
{
    private function results(string ...$sounds): array
    {
        return array_map(fn ($sound, $i) => new AnalysisResult("v$i", FakesAnalyzer::analysis("v$i", $sound)), $sounds, array_keys($sounds));
    }

    public static function videos(): array
    {
        return [
            'a normal track' => ['Autumn Rain', 215, true],
            'a short' => ['Autumn Rain', 40, false],
            'an hour-long mix' => ['Autumn Rain', 3600, false],
            'no length (live or upcoming)' => ['Autumn Rain', null, false],
            'a tutorial' => ['Autumn Rain - Piano Tutorial', 215, false],
            'a compilation' => ['Relaxing Piano Compilation', 600, false],
            'a featured singer' => ['Autumn Rain (feat. Someone)', 215, false],
            'karaoke' => ['Autumn Rain KARAOKE', 215, false],
        ];
    }

    #[DataProvider('videos')]
    public function testOnlyTrackLikeVideosAreConsidered(string $title, ?int $seconds, bool $expected): void
    {
        $video = FakeYouTube::video('x', $title, $seconds ?? 0);
        $video['duration'] = $seconds;
        $this->assertSame($expected, (new ContentGate())->isTrackLike($video));
    }

    public function testSampleIsSpreadAcrossTheList(): void
    {
        $gate = new ContentGate();
        $this->assertSame([1, 4, 7, 10], $gate->sample(range(1, 10), 4));
        $this->assertSame([1, 2, 3], $gate->sample([1, 2, 3], 4));
        $this->assertSame([1], $gate->sample(range(1, 10), 1));
    }

    public function testAnAlbumOfPianoIsAccepted(): void
    {
        $decision = (new ContentGate())->decide($this->results('piano', 'piano', 'ensemble', 'piano'));
        $this->assertSame('accept', $decision['verdict']);
        $this->assertSame('solo', $decision['style']);
        $this->assertNull($decision['reason']);
    }

    public function testAnAlbumOfSongsIsRejectedWithTheReason(): void
    {
        $decision = (new ContentGate())->decide($this->results('vocals', 'vocals', 'piano', 'vocals'));
        $this->assertSame('reject', $decision['verdict']);
        $this->assertSame('vocals detected in 3 of 4 sampled tracks', $decision['reason']);
    }

    public function testBorderlineAlbumIsHeldForReview(): void
    {
        $this->assertSame('review', (new ContentGate())->decide($this->results('unsure', 'unsure', 'piano', 'vocals'))['verdict']);
    }

    public function testANewArtistIsHeldToAHigherStandardThanANewAlbum(): void
    {
        $gate = new ContentGate();
        $results = $this->results('piano', 'piano', 'vocals', 'vocals');
        $this->assertSame('accept', $gate->decide($results)['verdict']);
        $this->assertSame('reject', $gate->decide($results, config('analyzer.gate.min_accept_ratio_new_artist'))['verdict']);
    }

    public function testFailedDownloadsDontCountAgainstAnAlbumButAllFailingIsAnError(): void
    {
        $gate = new ContentGate();
        $this->assertSame('accept', $gate->decide($this->results('piano', 'broken', 'piano'))['verdict']);
        $error = $gate->decide($this->results('broken', 'broken'));
        $this->assertSame('error', $error['verdict']);
        $this->assertStringContainsString('Download failed', $error['reason']);
    }

    public function testOnlyAcceptedTracksArePublishedByDefault(): void
    {
        $gate = new ContentGate();
        [$piano, $unsure, $vocals, $broken] = $this->results('piano', 'unsure', 'vocals', 'broken');
        $this->assertTrue($gate->publishes($piano));
        $this->assertFalse($gate->publishes($unsure));
        $this->assertFalse($gate->publishes($vocals));
        $this->assertFalse($gate->publishes($broken));

        config(['analyzer.gate.publish_review' => true]);
        $this->assertTrue($gate->publishes($unsure));
        $this->assertFalse($gate->publishes($vocals));

        config(['analyzer.gate.auto_publish' => false]);
        $this->assertFalse($gate->publishes($piano));
    }

    public function testKeywordTagsMatchWholeWords(): void
    {
        $gate = new ContentGate();
        $this->assertSame(['christmas'], $gate->keywordTags('Silent Night', 'Winter Piano'));
        $this->assertSame(['classical'], $gate->keywordTags('Chopin: Nocturne Op. 9 No. 2'));
        $this->assertSame(['christmas', 'sacred'], $gate->keywordTags('O Holy Night', 'Christmas Hymns'));
        $this->assertSame([], $gate->keywordTags('Caroline', 'Bachelor Days')); // not "carol", not "bach"
    }

    public function testVideoTitlesAreReducedToTheTrackTitle(): void
    {
        $this->assertSame('Silhouettes', TrackAnalyzer::cleanTitle("Silhouettes \\\\ Original by Jacob's Piano", "Jacob's Piano"));
        $this->assertSame('Silhouettes', TrackAnalyzer::cleanTitle("Jacob's Piano - Silhouettes (Official Video) [4K]", "Jacob's Piano"));
        $this->assertSame('River Flows in You', TrackAnalyzer::cleanTitle('River Flows in You | Yiruma', 'Yiruma'));
        $this->assertSame('Opening', TrackAnalyzer::cleanTitle('Opening', 'Philip Glass'));
    }

    public function testTopicChannelsAreNamedForTheArtist(): void
    {
        $this->assertSame('Ludovico Einaudi', YouTubeClient::artistName('Ludovico Einaudi - Topic'));
        $this->assertSame('Topic Piano', YouTubeClient::artistName('Topic Piano'));
    }
}
