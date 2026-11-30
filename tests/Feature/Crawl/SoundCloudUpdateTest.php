<?php

namespace Tests\Feature\Crawl;

use App\Models\Album;
use App\Models\Track;
use App\Models\TrackAnalysis;
use App\Models\TrackSource;
use Tests\Support\AnalysisTestCase;
use Tests\Support\FakeSoundCloud;
use Tests\Support\FakeSpotify;

/**
 * SoundCloud in the nightly jobs: music:updateartists, music:analyze, music:getsoundcloud.
 */
class SoundCloudUpdateTest extends AnalysisTestCase
{
    /** Ada Keys, followed on SoundCloud, with one album already imported. */
    private function followedArtist(): \App\Models\Artist
    {
        $this->soundcloud->users['1001'] = FakeSoundCloud::makeUser('1001');
        $this->soundcloud->uploads['1001'] = [FakeSoundCloud::makeTrack('11', 'Night Piece 1')];
        $this->soundcloud->playlists['501'] = FakeSoundCloud::makePlaylist('501', 'Night Pieces', [FakeSoundCloud::makeTrack('11', 'Night Piece 1')]);
        $this->soundcloud->links['https://soundcloud.com/ada-keys'] = ['kind' => 'user', 'user' => $this->soundcloud->users['1001']];
        $this->artisan('music:addsoundcloud', ['url' => ['https://soundcloud.com/ada-keys']])->assertSuccessful();
        $this->fakeAnalyzer();
        return \App\Models\Artist::where('soundcloud_id', '1001')->first();
    }

    public function testNewUploadsAndNewAlbumsOfAFollowedArtistAreImported(): void
    {
        $artist = $this->followedArtist();
        $new = [FakeSoundCloud::makeTrack('31', 'Dawn 1'), FakeSoundCloud::makeTrack('32', 'Dawn 2')];
        $this->soundcloud->playlists['502'] = FakeSoundCloud::makePlaylist('502', 'Dawn', $new);
        $this->soundcloud->uploads['1001'] = array_merge(
            [FakeSoundCloud::makeTrack('41', 'Loose New'), FakeSoundCloud::makeTrack('42', 'Song With Words')],
            $new,
            $this->soundcloud->uploads['1001']
        );
        $this->fakeAnalyzer(['sc:42' => 'vocals']);

        $this->artisan('music:updateartists')
            ->expectsOutputToContain('SoundCloud album "Dawn": accept')
            ->expectsOutputToContain('1 album(s) added, 0 rejected, 4 track(s) imported, 3 published');

        $dawn = Album::where('soundcloud_id', 'playlist:502')->first();
        $this->assertSame(['Dawn 1', 'Dawn 2'], Track::where('album_id', $dawn->id)->orderBy('track_number')->pluck('name')->all());
        $this->assertSame(['Loose New', 'Song With Words'],
            Track::where('album_id', Album::where('soundcloud_id', 'user:1001')->value('id'))->orderBy('id')->pluck('name')->all());
        $this->assertFalse((bool) Track::where('name', 'Song With Words')->value('is_usable'));
        $this->assertNotNull($artist->fresh()->crawled_at);
    }

    public function testAnAlbumUnchangedSinceItWasImportedIsNotFetchedAgain(): void
    {
        $this->followedArtist();
        $fetched = [];
        $soundcloud = new class($fetched) extends FakeSoundCloud {
            public function __construct(public array &$fetched) {}
            public function playlist(string $playlistId): ?array
            {
                $this->fetched[] = $playlistId;
                return parent::playlist($playlistId);
            }
        };
        $soundcloud->users = $this->soundcloud->users;
        $soundcloud->uploads = $this->soundcloud->uploads;
        $soundcloud->playlists = $this->soundcloud->playlists; // last modified 2026-04-01, before the import
        $this->app->instance(\App\Services\Crawl\SoundCloudClient::class, $soundcloud);

        $this->artisan('music:updateartists')->assertSuccessful();
        $this->assertSame([], $fetched);

        // Changed on SoundCloud after it was imported: fetched again, and its new track added.
        $soundcloud->playlists['501']['last_modified'] = now()->addDay()->toIso8601String();
        $soundcloud->playlists['501']['tracks'][] = FakeSoundCloud::makeTrack('12', 'Night Piece 2');
        $this->artisan('music:updateartists', ['--artist' => [\App\Models\Artist::value('id')]])->assertSuccessful();
        $this->assertSame(['501'], $fetched);
        $this->assertSame(2, Track::where('album_id', Album::where('soundcloud_id', 'playlist:501')->value('id'))->count());
    }

    public function testASpotifyTrackWithNoYouTubeUploadIsHeardFromSoundCloud(): void
    {
        $artist = $this->createArtist(['name' => 'Ada Keys', 'spotify_id' => 'spArtist']);
        $this->spotify->albums['spArtist'] = [FakeSpotify::album('spAlbum', 'Night Pieces', 2)];
        $this->spotify->tracks['spAlbum'] = [FakeSpotify::track('spT1', 'Piece 1', 1), FakeSpotify::track('spT2', 'Piece 2', 2)];
        $this->soundcloud->found['Ada Keys|Piece 1'] = FakeSoundCloud::makeTrack('71', 'Piece 1');
        $this->soundcloud->found['Ada Keys|Piece 2'] = FakeSoundCloud::makeTrack('72', 'Piece 2');

        $this->artisan('music:updateartists')
            ->expectsOutputToContain('album "Night Pieces": accept')
            ->expectsOutputToContain('2 track(s) imported, 2 published');

        $track = Track::where('spotify_id', 'spT2')->first();
        $this->assertSame('72', TrackSource::where('track_id', $track->id)->where('type', 'soundcloud')->value('external_id'));
        $this->assertSame(['sc:71', 'sc:72'], array_values(array_unique($this->listenedTo)));
    }

    public function testMusicAnalyzeListensToSoundCloudOnlyTracks(): void
    {
        $track = $this->createTrack($this->createAlbum(), $this->createArtist(), ['is_usable' => true]);
        $this->createSoundcloudSource($track, '555');

        $this->artisan('music:analyze')->expectsOutputToContain('Listened to 1: 1 accepted');

        $this->assertSame(['sc:555'], $this->listenedTo);
        $this->assertSame('soundcloud:555', TrackAnalysis::find($track->id)->analyzed_source);
    }

    public function testAYouTubeVideoIsPreferredOverASoundCloudUpload(): void
    {
        $track = $this->createTrack($this->createAlbum(), $this->createArtist());
        $this->createSoundcloudSource($track, '555');
        $this->createYoutubeSource($track, 'yt000000001');

        $this->artisan('music:analyze')->assertSuccessful();

        $this->assertSame(['yt000000001'], $this->listenedTo);
    }

    public function testAGuessedSoundCloudMatchIsNotListenedTo(): void
    {
        $track = $this->createTrack($this->createAlbum(), $this->createArtist());
        $this->createSoundcloudSource($track, '555', ['external_id3' => 'notaperfectmatch']);

        $this->artisan('music:analyze')->expectsOutputToContain('Listened to 0');
        $this->assertSame([], $this->listenedTo);
    }

    public function testAPreviewDownloadIsAFailureNotAVerdict(): void
    {
        $track = $this->createTrack($this->createAlbum(), $this->createArtist(), ['is_usable' => false]);
        $this->createSoundcloudSource($track, '555', ['duration_ms' => 200000]);
        TrackAnalysis::create(['track_id' => $track->id, 'verdict' => TrackAnalysis::PENDING, 'gated' => true]);
        $this->fakeAnalyzer(['sc:555' => 'preview']);

        $this->artisan('music:analyze')
            ->expectsOutputToContain('Only 30 of 200 seconds could be downloaded (a preview?)')
            ->expectsOutputToContain('1 failed');

        $this->assertSame(TrackAnalysis::PENDING, TrackAnalysis::find($track->id)->verdict);
        $this->assertFalse((bool) $track->fresh()->is_usable);
    }

    public function testGetSoundCloudFindsUploadsForTracksOnce(): void
    {
        $artist = $this->createArtist(['name' => 'Ada Keys']);
        $album = $this->createAlbum($artist);
        $found = $this->createTrack($album, $artist, ['name' => 'Piece 1']);
        $missing = $this->createTrack($album, $artist, ['name' => 'Piece 2']);
        $this->soundcloud->found['Ada Keys|Piece 1'] = FakeSoundCloud::makeTrack('71', 'Piece 1');

        $this->artisan('music:getsoundcloud')
            ->expectsOutputToContain('Searched for 2 track(s); found 1 on SoundCloud.');

        $this->assertSame('71', TrackSource::where('track_id', $found->id)->value('external_id'));
        $this->assertNull(TrackSource::where('track_id', $missing->id)->first());

        $this->artisan('music:getsoundcloud')->expectsOutputToContain('Searched for 0 track(s)');
    }

    public function testGetSoundCloudMissingSkipsTracksThatHaveAVideo(): void
    {
        $artist = $this->createArtist(['name' => 'Ada Keys']);
        $withVideo = $this->createTrack($this->createAlbum($artist), $artist, ['name' => 'Piece 1']);
        $this->createYoutubeSource($withVideo);

        $this->artisan('music:getsoundcloud', ['--missing' => true])->expectsOutputToContain('Searched for 0 track(s)');
    }
}
