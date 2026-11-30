<?php

namespace Tests\Feature\Crawl;

use App\Models\Album;
use App\Models\Track;
use App\Models\TrackAnalysis;
use App\Models\TrackData;
use App\Models\TrackSource;
use Tests\Support\AnalysisTestCase;
use Tests\Support\FakeSpotify;
use Tests\Support\FakeYouTube;

class ArtistUpdaterTest extends AnalysisTestCase
{
    /** A Spotify artist with one new album of $count tracks, each with a YouTube upload "<prefix><n>". */
    private function spotifyArtistWithNewAlbum(int $count = 5, string $prefix = 'vid0000000'): \App\Models\Artist
    {
        $artist = $this->createArtist(['name' => 'Ada Keys', 'spotify_id' => 'spArtist']);
        $this->spotify->albums['spArtist'] = [FakeSpotify::album('spAlbum', 'Night Pieces', $count)];
        for ($n = 1; $n <= $count; $n++) {
            $this->spotify->tracks['spAlbum'][] = FakeSpotify::track("spT$n", "Piece $n", $n);
            $this->youtube->uploads["Ada Keys|Piece $n"] = FakeYouTube::video($prefix . $n, "Ada Keys - Piece $n", 200, 'UCada', 'Ada Keys - Topic');
        }
        return $artist;
    }

    public function testANewPianoAlbumIsImportedWithSourcesFeaturesAndTags(): void
    {
        $artist = $this->spotifyArtistWithNewAlbum(5);

        $this->artisan('music:updateartists')
            ->expectsOutputToContain('album "Night Pieces": accept')
            ->expectsOutputToContain('1 album(s) added, 0 rejected, 5 track(s) imported, 5 published');

        $album = Album::where('spotify_id', 'spAlbum')->first();
        $this->assertSame('accept', $album->gate_verdict);
        $this->assertTrue((bool) $album->is_usable);
        $this->assertSame(5, Track::where('album_id', $album->id)->where('is_usable', 1)->count());

        $track = Track::where('spotify_id', 'spT3')->first();
        $this->assertSame('Piece 3', $track->name);
        $this->assertSame('ISRCspT3', $track->isrc);
        $this->assertSame($artist->id, (int) $track->artist_id);
        $this->assertSame('vid00000003', TrackSource::where('track_id', $track->id)->value('external_id'));
        $this->assertSame('local', TrackData::find($track->id)->source); // Spotify's endpoint is closed
        $this->assertSame(['solo'], $this->tagsOf($track->id));
        $this->assertNotNull($artist->fresh()->crawled_at);

        // The four sampled tracks were heard once to judge the album and again when imported
        // (a cache hit for the real analyzer); the fifth only on import.
        $this->assertSame(5, count(array_unique($this->listenedTo)));
    }

    public function testAnAlbumWithVocalsIsRejectedAndNotCheckedAgain(): void
    {
        $this->spotifyArtistWithNewAlbum(5);
        $this->fakeAnalyzer([], 'vocals');

        $this->artisan('music:updateartists')
            ->expectsOutputToContain('album "Night Pieces": reject (vocals detected in 4 of 4 sampled tracks)')
            ->expectsOutputToContain('0 album(s) added, 1 rejected, 0 track(s) imported');

        $album = Album::where('spotify_id', 'spAlbum')->first();
        $this->assertFalse((bool) $album->is_usable);
        $this->assertSame('reject', $album->gate_verdict);
        $this->assertSame(0, Track::count());

        $this->fakeAnalyzer([], 'vocals');
        $this->artisan('music:updateartists');
        $this->assertSame([], $this->listenedTo);
    }

    public function testInAMixedAlbumEachTrackIsJudgedOnItsOwn(): void
    {
        $this->spotifyArtistWithNewAlbum(4);
        $this->fakeAnalyzer(['vid00000002' => 'vocals', 'vid00000004' => 'unsure']);

        $this->artisan('music:updateartists')->expectsOutputToContain('4 track(s) imported, 2 published');

        $usable = fn (string $id) => (bool) Track::where('spotify_id', $id)->value('is_usable');
        $this->assertTrue($usable('spT1'));
        $this->assertFalse($usable('spT2'));
        $this->assertTrue($usable('spT3'));
        $this->assertFalse($usable('spT4'));
    }

    public function testAnAlbumWithNoAudioToCheckIsImportedUnpublished(): void
    {
        $this->spotifyArtistWithNewAlbum(3);
        $this->youtube->uploads = [];

        $this->artisan('music:updateartists')->expectsOutputToContain('no YouTube or SoundCloud audio found to check');

        $this->assertSame('review', Album::where('spotify_id', 'spAlbum')->value('gate_verdict'));
        $this->assertSame(3, Track::where('is_usable', 0)->count());
        $this->assertSame(3, TrackAnalysis::where('verdict', TrackAnalysis::PENDING)->where('gated', 1)->count());
        $this->assertSame([], $this->listenedTo);
    }

    public function testAlbumsAlreadyInTheCatalogueAreSkippedByIdOrName(): void
    {
        $artist = $this->spotifyArtistWithNewAlbum(3);
        $this->createAlbum($artist, ['name' => 'night pieces', 'spotify_id' => 'older-pressing']);

        $this->artisan('music:updateartists')->expectsOutputToContain('0 album(s) added');
        $this->assertSame([], $this->listenedTo);
    }

    public function testFailedDownloadsLeaveTheAlbumForTheNextRun(): void
    {
        $this->spotifyArtistWithNewAlbum(4);
        $this->fakeAnalyzer([], 'broken');

        $this->artisan('music:updateartists')->expectsOutputToContain('album "Night Pieces": error');
        $this->assertSame(0, Album::count());

        $this->fakeAnalyzer();
        $this->artisan('music:updateartists')->expectsOutputToContain('1 album(s) added');
    }

    public function testDryRunListensButAddsNothing(): void
    {
        $artist = $this->spotifyArtistWithNewAlbum(4);

        $this->artisan('music:updateartists', ['--dry-run' => true])->expectsOutputToContain('album "Night Pieces": accept');

        $this->assertSame(0, Album::count());
        $this->assertSame(0, Track::count());
        $this->assertNull($artist->fresh()->crawled_at);
    }

    public function testNewUploadsOfAYouTubeArtistAreImportedAndJudgedIndividually(): void
    {
        $artist = $this->createArtist(['name' => 'Ben Felt', 'youtube_id' => 'UCben']);
        $album = $this->createAlbum($artist, ['name' => 'Ben Felt', 'youtube_id' => 'UCben', 'image_url' => 'x.jpg']);
        $old = $this->createTrack($album, $artist, ['name' => 'Old One']);
        $this->createYoutubeSource($old, 'old00000000');

        $this->youtube->channels['UCben'] = ['name' => 'Ben Felt', 'videos' => [
            FakeYouTube::video('new00000001', 'First Snow', 210),
            FakeYouTube::video('new00000002', 'Lullaby (feat. a singer)', 200),   // filtered by title
            FakeYouTube::video('new00000003', 'Sunday Afternoon', 190),
            FakeYouTube::video('new00000004', '3 Hours of Sleep Piano', 10800),   // filtered by length
            FakeYouTube::video('old00000000', 'Old One', 200),                    // already have it
            FakeYouTube::video('new00000005', 'Hymn for the Morning', 240),
        ]];
        $this->fakeAnalyzer(['new00000003' => 'vocals']);

        $this->artisan('music:updateartists')->expectsOutputToContain('3 track(s) imported, 2 published');

        $this->assertSame(['new00000001', 'new00000003', 'new00000005'], $this->listenedTo);
        $published = Track::where('album_id', $album->id)->where('is_usable', 1)->orderBy('id')->pluck('name')->all();
        $this->assertSame(['Old One', 'First Snow', 'Hymn for the Morning'], $published);

        $hymn = Track::where('name', 'Hymn for the Morning')->first();
        $this->assertSame(['sacred', 'solo'], $this->tagsOf($hymn->id));
        $this->assertSame(240000, (int) $hymn->duration_ms);
        $this->assertSame(4, (int) $album->fresh()->total_tracks);

        // Second run: nothing new, nothing downloaded. The vocal one is remembered, unpublished.
        $this->fakeAnalyzer();
        $this->artisan('music:updateartists', ['--artist' => [$artist->id]]);
        $this->assertSame([], $this->listenedTo);
        $this->assertFalse((bool) Track::where('name', 'Sunday Afternoon')->value('is_usable'));
    }

    public function testNewPlaylistsAreJudgedLikeAlbums(): void
    {
        $artist = $this->createArtist(['name' => 'Cleo Strings', 'youtube_id' => 'UCcleo']);
        $existing = $this->createAlbum($artist, ['name' => 'Volume 1', 'youtube_id' => 'PLvol1', 'image_url' => 'x.jpg']);
        $this->createYoutubeSource($this->createTrack($existing, $artist), 'v1t00000001');

        $this->youtube->playlists = [
            'PLvol1' => ['title' => 'Volume 1', 'channel_id' => 'UCcleo', 'videos' => [
                FakeYouTube::video('v1t00000001', 'Opening'), FakeYouTube::video('v1t00000002', 'Added Later'),
            ]],
            'PLvol2' => ['title' => 'Volume 2', 'channel_id' => 'UCcleo', 'videos' => [
                FakeYouTube::video('v2t00000001', 'One'), FakeYouTube::video('v2t00000002', 'Two'),
            ]],
            'PLsongs' => ['title' => 'Songs I Sing', 'channel_id' => 'UCcleo', 'videos' => [
                FakeYouTube::video('sng00000001', 'Ballad'), FakeYouTube::video('sng00000002', 'Another Ballad'),
            ]],
        ];
        $this->fakeAnalyzer(['sng00000001' => 'vocals', 'sng00000002' => 'vocals', 'v2t00000001' => 'ensemble', 'v2t00000002' => 'ensemble']);

        $this->artisan('music:updateartists')
            ->expectsOutputToContain('playlist "Volume 2": accept')
            ->expectsOutputToContain('playlist "Songs I Sing": reject')
            ->expectsOutputToContain('1 album(s) added, 1 rejected, 3 track(s) imported, 3 published');

        $this->assertSame(2, Track::where('album_id', $existing->id)->count());
        $volume2 = Album::where('youtube_id', 'PLvol2')->first();
        $this->assertSame(2, (int) $volume2->total_tracks);
        $this->assertSame(['instrumental'], $this->tagsOf(Track::where('album_id', $volume2->id)->value('id')));
        $this->assertFalse((bool) Album::where('youtube_id', 'PLsongs')->value('is_usable'));
        $this->assertSame(0, Track::where('name', 'Ballad')->count());
    }

    public function testLeastRecentlyCheckedArtistsGoFirstAndUnusableOnesAreSkipped(): void
    {
        $recent = $this->createArtist(['name' => 'Recent', 'spotify_id' => 'a', 'crawled_at' => now()->subDay()]);
        $never = $this->createArtist(['name' => 'Never', 'spotify_id' => 'b']);
        $stale = $this->createArtist(['name' => 'Stale', 'spotify_id' => 'c', 'crawled_at' => now()->subMonth()]);
        $this->createArtist(['name' => 'Hidden', 'spotify_id' => 'd', 'is_usable' => false]);
        $this->createArtist(['name' => 'No Ids']);

        $this->artisan('music:updateartists', ['--limit' => 2])->expectsOutputToContain('Checked 2 artist(s)');

        $this->assertNotNull($never->fresh()->crawled_at);
        $this->assertTrue($stale->fresh()->crawled_at->isToday());
        $this->assertFalse($recent->fresh()->crawled_at->isToday());
    }
}
