<?php

namespace Tests\Feature\Crawl;

use App\Models\Album;
use App\Models\Artist;
use App\Models\ArtistSite;
use App\Models\Track;
use App\Models\TrackAnalysis;
use App\Models\TrackData;
use App\Models\TrackSource;
use Tests\Support\AnalysisTestCase;
use Tests\Support\FakeSoundCloud;

class AddSoundCloudTest extends AnalysisTestCase
{
    private const PROFILE = 'https://soundcloud.com/ada-keys';

    /**
     * Ada Keys on SoundCloud: an album "Night Pieces" (tracks 11-14) and four loose uploads
     * (21-24). Every track is also listed among her uploads, as on SoundCloud.
     */
    private function adaOnSoundCloud(): array
    {
        $user = FakeSoundCloud::makeUser('1001');
        $album = [];
        for ($n = 1; $n <= 4; $n++) {
            $album[] = FakeSoundCloud::makeTrack("1$n", "Night Piece $n");
        }
        $loose = [];
        for ($n = 1; $n <= 4; $n++) {
            $loose[] = FakeSoundCloud::makeTrack("2$n", "Sketch $n");
        }
        $this->soundcloud->users['1001'] = $user;
        $this->soundcloud->uploads['1001'] = array_merge($loose, $album);
        $this->soundcloud->playlists['501'] = FakeSoundCloud::makePlaylist('501', 'Night Pieces', $album);
        $this->soundcloud->links[self::PROFILE] = ['kind' => 'user', 'user' => $user];
        return $user;
    }

    public function testAnArtistIsImportedWithAlbumsUploadsSourcesAndAnalysis(): void
    {
        $this->adaOnSoundCloud();

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsOutputToContain('SoundCloud album "Night Pieces": accept')
            ->expectsOutputToContain('1 album(s) added, 0 rejected, 8 track(s) imported, 8 published')
            ->assertSuccessful();

        $artist = Artist::where('soundcloud_id', '1001')->first();
        $this->assertSame('Ada Keys', $artist->name);
        $this->assertSame('https://i1.sndcdn.com/avatars-1001-t500x500.jpg', $artist->image_url);
        $site = ArtistSite::where('artist_id', $artist->id)->where('type', 'soundcloud')->first();
        $this->assertSame('1001', $site->external_id);
        $this->assertSame('https://soundcloud.com/ada-keys', $site->url);

        // The album keeps its tracks in order; the rest are the artist's loose uploads.
        $album = Album::where('soundcloud_id', 'playlist:501')->first();
        $this->assertSame('Night Pieces', $album->name);
        $this->assertSame('accept', $album->gate_verdict);
        $this->assertSame(['Night Piece 1', 'Night Piece 2', 'Night Piece 3', 'Night Piece 4'],
            Track::where('album_id', $album->id)->orderBy('track_number')->pluck('name')->all());
        $uploads = Album::where('soundcloud_id', 'user:1001')->first();
        $this->assertSame('Ada Keys', $uploads->name);
        $this->assertSame(4, Track::where('album_id', $uploads->id)->count());
        $this->assertSame(4, (int) $uploads->total_tracks);

        $track = Track::where('name', 'Sketch 2')->first();
        $this->assertTrue((bool) $track->is_usable);
        $this->assertSame(200000, (int) $track->duration_ms);
        $source = TrackSource::where('track_id', $track->id)->first();
        $this->assertSame('soundcloud', $source->type);
        $this->assertSame('22', $source->external_id);
        $this->assertSame('1001', $source->external_id2);
        $this->assertSame($site->id, (int) $source->site_id);
        $this->assertSame('local', TrackData::find($track->id)->source);
        $this->assertSame('soundcloud:22', TrackAnalysis::find($track->id)->analyzed_source);
        $this->assertSame(['solo'], $this->tagsOf($track->id));

        $this->assertContains('sc:22', $this->listenedTo);
    }

    public function testPreviewsOtherPeoplesTracksAndNonTracksAreLeftOut(): void
    {
        $this->adaOnSoundCloud();
        $this->soundcloud->uploads['1001'] = [
            FakeSoundCloud::makeTrack('31', 'Label Single', 30, '1001', 'only a 30-second preview is public'),
            FakeSoundCloud::makeTrack('32', 'Reposted', 200, '2002'),
            FakeSoundCloud::makeTrack('33', 'Intro', 20),
            FakeSoundCloud::makeTrack('34', 'Piano Lesson 4', 300),
            FakeSoundCloud::makeTrack('35', 'Keeper', 200),
        ];
        $this->soundcloud->playlists = [];

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsOutputToContain('skipped 1 SoundCloud track(s): only a 30-second preview is public')
            ->expectsOutputToContain('1 track(s) imported, 1 published');

        $this->assertSame(['Keeper'], Track::pluck('name')->all());
    }

    public function testAnAlbumWithVocalsIsRejectedButItsTracksStillGetJudgedOneByOne(): void
    {
        $this->adaOnSoundCloud();
        $this->fakeAnalyzer(['sc:11' => 'vocals', 'sc:12' => 'vocals', 'sc:13' => 'vocals', 'sc:14' => 'vocals']);

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsOutputToContain('SoundCloud album "Night Pieces": reject (vocals detected in 4 of 4 sampled tracks)')
            ->expectsOutputToContain('0 album(s) added, 1 rejected, 8 track(s) imported, 4 published');

        $album = Album::where('soundcloud_id', 'playlist:501')->first();
        $this->assertFalse((bool) $album->is_usable);
        $this->assertSame(0, Track::where('album_id', $album->id)->count());
        // Its tracks are also loose uploads: imported, heard, and kept unpublished.
        $this->assertFalse((bool) Track::where('name', 'Night Piece 1')->value('is_usable'));
        $this->assertSame('reject', TrackAnalysis::find(Track::where('name', 'Night Piece 1')->value('id'))->verdict);
    }

    public function testAnUploadOfATrackAlreadyHereBecomesItsSoundCloudSource(): void
    {
        $this->adaOnSoundCloud();
        $artist = $this->createArtist(['name' => 'Ada Keys', 'spotify_id' => 'spAda']);
        $album = $this->createAlbum($artist, ['spotify_id' => 'spAlbum']);
        $byTitle = $this->createTrack($album, $artist, ['name' => 'Sketch 1', 'duration_ms' => 201900, 'spotify_id' => 'sp1']);
        $byIsrc = $this->createTrack($album, $artist, ['name' => 'Sketch Two (2026 version)', 'isrc' => 'QZ123', 'spotify_id' => 'sp2']);
        $this->soundcloud->uploads['1001'][1]['isrc'] = 'QZ123'; // "Sketch 2"
        $this->youtube->uploads = [];

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsConfirmation('The catalogue already has an artist named "Ada Keys" (#' . $artist->id . '). Add this SoundCloud profile to that artist?', 'yes')
            ->expectsOutputToContain('2 SoundCloud upload(s) added as another source of tracks already here')
            ->expectsOutputToContain('6 track(s) imported');

        $this->assertSame((int) $artist->id, (int) Artist::where('soundcloud_id', '1001')->value('id'));
        $this->assertSame('21', TrackSource::where('track_id', $byTitle->id)->where('type', 'soundcloud')->value('external_id'));
        $this->assertSame('22', TrackSource::where('track_id', $byIsrc->id)->where('type', 'soundcloud')->value('external_id'));
        $this->assertSame(2 + 6, Track::count());
        // Tracks that were already here aren't listened to again.
        $this->assertNotContains('sc:21', $this->listenedTo);
    }

    public function testTheSameNameIsOnlyJoinedWhenThePersonAgrees(): void
    {
        $this->adaOnSoundCloud();
        $existing = $this->createArtist(['name' => 'Ada Keys', 'youtube_id' => 'UCada']);

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsConfirmation('The catalogue already has an artist named "Ada Keys" (#' . $existing->id . '). Add this SoundCloud profile to that artist?', 'no');

        $this->assertNull($existing->fresh()->soundcloud_id);
        $this->assertSame(2, Artist::count());
    }

    public function testAProfileAlreadyLinkedFromAnArtistsPageJoinsThatArtist(): void
    {
        $this->adaOnSoundCloud();
        $existing = $this->createArtist(['name' => 'Ada K.']);
        ArtistSite::forceCreate(['artist_id' => $existing->id, 'type' => 'soundcloud', 'url' => 'http://www.soundcloud.com/Ada-Keys/']);

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])->assertSuccessful();

        $this->assertSame('1001', $existing->fresh()->soundcloud_id);
        $this->assertSame(1, Artist::count());
        $this->assertSame(1, ArtistSite::where('type', 'soundcloud')->count());
        $this->assertSame('1001', ArtistSite::where('type', 'soundcloud')->value('external_id'));
    }

    public function testArtistOptionChoosesTheArtist(): void
    {
        $this->adaOnSoundCloud();
        $chosen = $this->createArtist(['name' => 'Ada Keys Trio']);

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE], '--artist' => $chosen->id])->assertSuccessful();

        $this->assertSame('1001', $chosen->fresh()->soundcloud_id);
        $this->assertSame(8, Track::where('artist_id', $chosen->id)->count());
    }

    public function testTrustPublishesEverythingAndLaterLeavesListeningForTonight(): void
    {
        $this->adaOnSoundCloud();
        $this->fakeAnalyzer([], 'vocals');

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE], '--trust' => true, '--later' => true])
            ->expectsOutputToContain('8 track(s) imported, 8 published');
        $this->assertSame([], $this->listenedTo);
        $this->assertSame(8, Track::where('is_usable', 1)->count());
        $this->assertSame(0, TrackAnalysis::count());
    }

    public function testLaterImportsUnpublishedAndMusicAnalyzePublishesTheGoodOnes(): void
    {
        $this->adaOnSoundCloud();
        $this->fakeAnalyzer(['sc:23' => 'vocals']);

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE], '--later' => true])
            ->expectsOutputToContain('8 track(s) imported, 0 published (the rest wait for music:analyze)');
        $this->assertSame([], $this->listenedTo);
        $this->assertSame(8, TrackAnalysis::where('verdict', TrackAnalysis::PENDING)->count());

        $this->artisan('music:analyze')->expectsOutputToContain('Listened to 8: 7 accepted');

        $this->assertSame(7, Track::where('is_usable', 1)->count());
        $this->assertFalse((bool) Track::where('name', 'Sketch 3')->value('is_usable'));
    }

    public function testAnAlbumLinkImportsThatAlbumOnlyAndWithoutFollowingTheArtist(): void
    {
        $user = $this->adaOnSoundCloud();
        $guest = FakeSoundCloud::makeTrack('19', 'Guest Piece', 200, '3003');
        $this->soundcloud->playlists['501']['tracks'][] = $guest;
        $this->soundcloud->links['https://soundcloud.com/ada-keys/sets/night-pieces'] =
            ['kind' => 'playlist', 'playlist' => $this->soundcloud->playlists['501']];
        $this->fakeAnalyzer(['sc:12' => 'unsure']);

        $this->artisan('music:addsoundcloud', ['url' => ['https://soundcloud.com/ada-keys/sets/night-pieces']])
            ->expectsOutputToContain('1 track(s) on "Night Pieces" were uploaded by someone else and are left out')
            ->expectsOutputToContain('1 album(s) added, 4 track(s) imported, 3 published');

        $artist = Artist::first();
        $this->assertNull($artist->soundcloud_id); // not followed
        $this->assertSame('1001', ArtistSite::where('artist_id', $artist->id)->value('external_id'));
        $this->assertNull(Album::where('soundcloud_id', 'playlist:501')->value('gate_verdict'));
        $this->assertSame(4, Track::count());
        $this->assertSame('review', TrackAnalysis::find(Track::where('name', 'Night Piece 2')->value('id'))->verdict);

        // A track added to the album later is picked up by importing it again; the album isn't added twice.
        $this->soundcloud->links['https://soundcloud.com/ada-keys/sets/night-pieces']['playlist']['tracks'][] =
            FakeSoundCloud::makeTrack('15', 'Night Piece 5');
        $this->artisan('music:addsoundcloud', ['url' => ['https://soundcloud.com/ada-keys/sets/night-pieces']])
            ->expectsOutputToContain('0 album(s) added, 1 track(s) imported');
        $this->assertSame(1, Album::count());
    }

    public function testATrackLinkImportsOneTrack(): void
    {
        $user = $this->adaOnSoundCloud();
        $this->soundcloud->links['https://soundcloud.com/ada-keys/sketch-1'] = ['kind' => 'track', 'track' => $this->soundcloud->uploads['1001'][0]];

        $this->artisan('music:addsoundcloud', ['url' => ['https://soundcloud.com/ada-keys/sketch-1']])
            ->expectsOutputToContain('0 album(s) added, 1 track(s) imported, 1 published');

        $track = Track::sole();
        $this->assertSame('Sketch 1', $track->name);
        $this->assertSame('user:1001', Album::find($track->album_id)->soundcloud_id);
    }

    public function testAPreviewTrackLinkIsRefused(): void
    {
        $this->adaOnSoundCloud();
        $this->soundcloud->links['https://soundcloud.com/label/single'] = ['kind' => 'track',
            'track' => FakeSoundCloud::makeTrack('40', 'Single', 30, '1001', 'only a 30-second preview is public')];

        $this->artisan('music:addsoundcloud', ['url' => ['https://soundcloud.com/label/single']])
            ->expectsOutputToContain('"Single" can\'t be played on the radio: only a 30-second preview is public.')
            ->assertFailed();
        $this->assertSame(0, Track::count());
    }

    public function testBadLinksAreReported(): void
    {
        $this->artisan('music:addsoundcloud', ['url' => ['https://youtube.com/watch?v=x', 'https://soundcloud.com/gone']])
            ->expectsOutputToContain('Not a soundcloud.com link')
            ->expectsOutputToContain("SoundCloud doesn't know https://soundcloud.com/gone")
            ->assertFailed();
    }

    public function testDryRunImportsNothing(): void
    {
        $this->adaOnSoundCloud();

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE], '--dry-run' => true])
            ->expectsOutputToContain('Would add the artist "Ada Keys".')
            ->expectsOutputToContain('4 new track(s) on "Night Pieces"')
            ->assertSuccessful();

        $this->assertSame(0, Artist::count());
        $this->assertSame(0, Track::count());
        $this->assertSame(0, Album::count());
    }

    public function testImportingAgainAddsNothingTwice(): void
    {
        $this->adaOnSoundCloud();
        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]]);
        $this->fakeAnalyzer();

        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE]])
            ->expectsOutputToContain('0 album(s) added, 0 rejected, 0 track(s) imported');

        $this->assertSame(8, Track::count());
        $this->assertSame(2, Album::count());
        $this->assertSame([], $this->listenedTo);
    }

    public function testTagsAreAddedToTheArtist(): void
    {
        $this->adaOnSoundCloud();
        $this->artisan('music:addsoundcloud', ['url' => [self::PROFILE], '--tag' => ['solo'], '--later' => true]);

        $this->assertSame(['solo'], \DB::table('artist_tags')->pluck('tag')->all());
    }
}
