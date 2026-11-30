<?php

namespace Tests\Feature\Analysis;

use App\Models\TrackAnalysis;
use App\Models\TrackData;
use App\Services\Analysis\TrackAnalyzer;
use App\Services\Crawl\CatalogImporter;
use Tests\Support\AnalysisTestCase;
use Tests\Support\FakeSpotify;

class AnalyzeTracksTest extends AnalysisTestCase
{
    private const SPOTIFY_FEATURES = [
        'danceability' => 0.4, 'energy' => 0.2, 'key' => 5, 'loudness' => -18.0, 'mode' => 0, 'speechiness' => 0.05,
        'acousticness' => 0.98, 'instrumentalness' => 0.9, 'liveness' => 0.1, 'valence' => 0.3, 'tempo' => 80.0,
        'time_signature' => 4, 'analysis_url' => 'ignored', 'id' => 'ignored',
    ];

    public function testSpotifyIsAskedFirstAndItsFeaturesAreUsedWhenItAnswers(): void
    {
        $this->spotify->open = true;
        $this->spotify->features['sp1'] = self::SPOTIFY_FEATURES;
        $track = $this->createTrack(null, $this->createArtist(), ['spotify_id' => 'sp1']);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');

        $this->artisan('music:analyze')->assertExitCode(0);

        $data = TrackData::find($track->id);
        $this->assertSame('spotify', $data->source);
        $this->assertSame(80.0, (float) $data->tempo);
        $this->assertSame(5, (int) $data->key);
        $this->assertSame(['sp1'], $this->spotify->asked);
        $this->assertSame([], $this->listenedTo); // nothing needed downloading
    }

    public function testWhenSpotifyIsClosedTheTrackIsAnalysedLocally(): void
    {
        $track = $this->createTrack(null, $this->createArtist(), ['spotify_id' => 'sp1']);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');

        $this->artisan('music:analyze')->assertExitCode(0);

        $data = TrackData::find($track->id);
        $this->assertSame('local', $data->source);
        $this->assertSame('1.0.0', $data->analyzer_version);
        $this->assertSame(102.3, round((float) $data->tempo, 1));
        $this->assertSame(['aaaaaaaaaaa'], $this->listenedTo);

        $analysis = TrackAnalysis::find($track->id);
        $this->assertSame('accept', $analysis->verdict);
        $this->assertSame('solo', $analysis->style);
        $this->assertSame('aaaaaaaaaaa', $analysis->analyzed_source);
        $this->assertSame('accept', json_decode($analysis->raw, true)['classification']['verdict']);
    }

    public function testSpotifyHasNoFeaturesForATrackSoItFallsBackToLocal(): void
    {
        $this->spotify->open = true; // endpoint works, but this track was never analysed by Spotify
        $track = $this->createTrack(null, $this->createArtist(), ['spotify_id' => 'sp-unknown']);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');

        $this->artisan('music:analyze');

        $this->assertSame('local', TrackData::find($track->id)->source);
    }

    public function testAYouTubeOnlyTrackIsLookedUpOnSpotifyFirst(): void
    {
        $this->spotify->open = true;
        $this->spotify->matches["Jacob's Piano|Silhouettes"] = FakeSpotify::track('sp9', 'Silhouettes');
        $this->spotify->features['sp9'] = self::SPOTIFY_FEATURES;
        $artist = $this->createArtist(['name' => "Jacob's Piano", 'youtube_id' => 'UCjacob']);
        $track = $this->createTrack(null, $artist, ['name' => "Silhouettes \\\\ Original by Jacob's Piano"]);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');

        $this->artisan('music:analyze');

        $track->refresh();
        $this->assertSame('sp9', $track->spotify_id);
        $this->assertSame('ISRCsp9', $track->isrc);
        $this->assertSame('spotify', TrackData::find($track->id)->source);
    }

    public function testSpotifyFeaturesAreNeverOverwrittenByLocalOnes(): void
    {
        $track = $this->createTrack(null, $this->createArtist(), ['spotify_id' => 'sp1']);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');
        app(CatalogImporter::class)->storeFeatures($track, self::SPOTIFY_FEATURES, 'spotify', null);

        $this->artisan('music:analyze', ['--audit' => true]); // listens, Spotify now closed

        $data = TrackData::find($track->id);
        $this->assertSame('spotify', $data->source);
        $this->assertSame(80.0, (float) $data->tempo);
        $this->assertNotNull(TrackAnalysis::find($track->id)); // but the analysis is recorded
    }

    public function testAuditingTheExistingLibraryNeverUnpublishesAnything(): void
    {
        $this->fakeAnalyzer(['aaaaaaaaaaa' => 'vocals']);
        $track = $this->createTrack(null, $this->createArtist());
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');

        $this->artisan('music:analyze', ['--audit' => true])
            ->expectsOutputToContain('1 rejected')
            ->assertExitCode(0);

        $this->assertTrue((bool) $track->fresh()->is_usable);
        $this->assertSame('reject', TrackAnalysis::find($track->id)->verdict);
        $this->assertSame([], $this->tagsOf($track->id));
    }

    public function testACrawledTrackIsPublishedOrHeldByItsVerdict(): void
    {
        $this->fakeAnalyzer(['ppppppppppp' => 'piano', 'uuuuuuuuuuu' => 'unsure', 'vvvvvvvvvvv' => 'vocals', 'eeeeeeeeeee' => 'ensemble']);
        $artist = $this->createArtist();
        $album = $this->createAlbum($artist, ['name' => 'Christmas at the Piano']);
        $importer = app(CatalogImporter::class);
        $tracks = [];
        foreach (['ppppppppppp', 'uuuuuuuuuuu', 'vvvvvvvvvvv', 'eeeeeeeeeee'] as $videoId) {
            $tracks[$videoId] = $this->createTrack($album, $artist, ['is_usable' => false, 'name' => 'Piece ' . $videoId]);
            $this->createYoutubeSource($tracks[$videoId], $videoId);
            $importer->markPending($tracks[$videoId]);
        }

        $this->artisan('music:analyze')->expectsOutputToContain('2 accepted, 1 for review, 1 rejected');

        $this->assertTrue((bool) $tracks['ppppppppppp']->fresh()->is_usable);
        $this->assertTrue((bool) $tracks['eeeeeeeeeee']->fresh()->is_usable);
        $this->assertFalse((bool) $tracks['uuuuuuuuuuu']->fresh()->is_usable);
        $this->assertFalse((bool) $tracks['vvvvvvvvvvv']->fresh()->is_usable);
        // Style comes from the audio, the season from the album title.
        $this->assertSame(['christmas', 'solo'], $this->tagsOf($tracks['ppppppppppp']->id));
        $this->assertSame(['christmas', 'instrumental'], $this->tagsOf($tracks['eeeeeeeeeee']->id));
        $this->assertSame('vocals detected (0.42)', TrackAnalysis::find($tracks['vvvvvvvvvvv']->id)->reason);
    }

    public function testAFailedDownloadLeavesTheTrackWaitingForAnotherRun(): void
    {
        $this->fakeAnalyzer(['aaaaaaaaaaa' => 'broken']);
        $track = $this->createTrack(null, $this->createArtist(), ['is_usable' => false]);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');
        app(CatalogImporter::class)->markPending($track);

        $this->artisan('music:analyze')->expectsOutputToContain('1 failed');

        $this->assertSame(TrackAnalysis::PENDING, TrackAnalysis::find($track->id)->verdict);
        $this->assertNull(TrackData::find($track->id));
        $this->assertFalse((bool) $track->fresh()->is_usable);
    }

    public function testAPersonsReviewDecisionSurvivesReanalysis(): void
    {
        $this->fakeAnalyzer(['aaaaaaaaaaa' => 'unsure']);
        $track = $this->createTrack(null, $this->createArtist(), ['is_usable' => false]);
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');
        app(CatalogImporter::class)->markPending($track);
        $this->artisan('music:analyze');
        $this->assertFalse((bool) $track->fresh()->is_usable);

        $this->artisan('music:review')->expectsOutputToContain('possible vocals');
        $this->artisan('music:review', ['--approve' => [$track->id]])->expectsOutputToContain('Published');
        $this->assertTrue((bool) $track->fresh()->is_usable);

        $this->artisan('music:analyze', ['--force' => true]);
        $this->assertTrue((bool) $track->fresh()->is_usable);
    }

    public function testTracksWithoutAYouTubeSourceAreLeftAlone(): void
    {
        $track = $this->createTrack(null, $this->createArtist(), ['spotify_id' => 'sp1']);
        $this->artisan('music:analyze')->expectsOutputToContain('Listened to 0');
        $this->assertSame([], app(TrackAnalyzer::class)->analyze([$track]));
        $this->assertSame([], $this->listenedTo);
    }

    public function testTheOldTrackDataCommandStillWorks(): void
    {
        $track = $this->createTrack(null, $this->createArtist());
        $this->createYoutubeSource($track, 'aaaaaaaaaaa');
        $this->artisan('music:trackdata')->assertExitCode(0);
        $this->assertSame('local', TrackData::find($track->id)->source);
    }
}
