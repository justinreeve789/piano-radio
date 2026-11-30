<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\DB;
use Tests\DatabaseTestCase;

/**
 * DELETE /api/v1/tracksource is how the player reports a YouTube video or SoundCloud upload
 * that failed to play.
 * It records the failure; it doesn't delete anything (the clean:tracksources command does).
 */
class TrackSourceApiTest extends DatabaseTestCase
{
    public function testRecordsAFailedYoutubeSource(): void
    {
        $source = $this->createYoutubeSource($this->createTrack(), 'broken1');

        $this->json('DELETE', '/api/v1/tracksource', ['youtube_id' => 'broken1'])->assertOk();

        $this->assertDatabaseHas('track_sources_failed_attempts', ['track_source_id' => $source->id, 'ip' => '127.0.0.1']);
        $this->assertDatabaseHas('track_sources', ['id' => $source->id]);
    }

    public function testRecordsEachReport(): void
    {
        $this->createYoutubeSource($this->createTrack(), 'broken1');

        $this->json('DELETE', '/api/v1/tracksource', ['youtube_id' => 'broken1']);
        $this->json('DELETE', '/api/v1/tracksource', ['youtube_id' => 'broken1']);

        $this->assertSame(2, DB::table('track_sources_failed_attempts')->count());
    }

    public function testAcceptsTheIdAsAQueryParameter(): void
    {
        $source = $this->createYoutubeSource($this->createTrack(), 'broken1');

        $this->delete('/api/v1/tracksource?youtube_id=broken1')->assertOk();

        $this->assertDatabaseHas('track_sources_failed_attempts', ['track_source_id' => $source->id]);
    }

    public function testIgnoresUnknownVideos(): void
    {
        $this->createYoutubeSource($this->createTrack(), 'fine1');

        $this->json('DELETE', '/api/v1/tracksource', ['youtube_id' => 'unknown'])->assertOk();
        $this->json('DELETE', '/api/v1/tracksource', [])->assertOk();

        $this->assertSame(0, DB::table('track_sources_failed_attempts')->count());
    }

    public function testRecordsAFailedSoundCloudSource(): void
    {
        $youtube = $this->createYoutubeSource($this->createTrack(), '555');
        $soundcloud = $this->createSoundcloudSource($this->createTrack(), '555');

        $this->json('DELETE', '/api/v1/tracksource', ['source_type' => 'soundcloud', 'source_id' => '555'])->assertOk();

        $this->assertDatabaseHas('track_sources_failed_attempts', ['track_source_id' => $soundcloud->id]);
        $this->assertDatabaseMissing('track_sources_failed_attempts', ['track_source_id' => $youtube->id]);
    }

    public function testSourceTypeAndIdWorkForYoutubeToo(): void
    {
        $source = $this->createYoutubeSource($this->createTrack(), 'broken1');

        $this->json('DELETE', '/api/v1/tracksource', ['source_type' => 'youtube', 'source_id' => 'broken1'])->assertOk();

        $this->assertDatabaseHas('track_sources_failed_attempts', ['track_source_id' => $source->id]);
    }

    public function testIgnoresOtherSourceTypes(): void
    {
        $this->createYoutubeSource($this->createTrack(), 'sp1', ['type' => 'spotify']);

        $this->json('DELETE', '/api/v1/tracksource', ['source_type' => 'spotify', 'source_id' => 'sp1'])->assertOk();

        $this->assertSame(0, DB::table('track_sources_failed_attempts')->count());
    }

    public function testOnlyMatchesYoutubeSources(): void
    {
        $this->createYoutubeSource($this->createTrack(), 'sc-1', ['type' => 'soundcloud']);

        $this->json('DELETE', '/api/v1/tracksource', ['youtube_id' => 'sc-1'])->assertOk();

        $this->assertSame(0, DB::table('track_sources_failed_attempts')->count());
    }
}
