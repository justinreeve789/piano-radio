<?php

namespace Tests\Support;

use App\Services\Analysis\SpotifyCatalog;
use App\Services\Crawl\SoundCloudClient;
use App\Services\Crawl\YouTubeClient;
use Tests\DatabaseTestCase;

/**
 * Base for tests of analysis and crawling: a database, plus fake Spotify, YouTube, SoundCloud
 * and analyzer.
 */
abstract class AnalysisTestCase extends DatabaseTestCase
{
    use FakesAnalyzer;

    protected FakeSpotify $spotify;
    protected FakeYouTube $youtube;
    protected FakeSoundCloud $soundcloud;

    protected function setUp(): void
    {
        parent::setUp();
        $this->spotify = new FakeSpotify();
        $this->youtube = new FakeYouTube();
        $this->app->instance(SpotifyCatalog::class, $this->spotify);
        $this->app->instance(YouTubeClient::class, $this->youtube);
        $this->soundcloud = new FakeSoundCloud();
        $this->app->instance(SoundCloudClient::class, $this->soundcloud);
        $this->fakeAnalyzer();
    }

    protected function tagsOf(int $trackId): array
    {
        return \DB::table('track_tags')->where('track_id', $trackId)->orderBy('tag')->pluck('tag')->all();
    }
}
