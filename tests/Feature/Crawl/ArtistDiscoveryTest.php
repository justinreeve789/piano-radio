<?php

namespace Tests\Feature\Crawl;

use App\Models\Album;
use App\Models\Artist;
use App\Models\ArtistSite;
use App\Models\DiscoveryCandidate;
use App\Models\Track;
use Tests\Support\AnalysisTestCase;
use Tests\Support\FakeSpotify;
use Tests\Support\FakeYouTube;

class ArtistDiscoveryTest extends AnalysisTestCase
{
    /** A channel with $count track-length videos, ids "<prefix>01", "<prefix>02", ... */
    private function channel(string $channelId, string $name, int $count = 8, string $prefix = 'chanvid00'): void
    {
        $videos = [];
        for ($n = 1; $n <= $count; $n++) {
            $videos[] = FakeYouTube::video(sprintf('%s%02d', $prefix, $n), "Piece $n", 180 + $n);
        }
        $this->youtube->channels[$channelId] = ['name' => $name, 'videos' => $videos];
    }

    private function queue(string $channelId, string $name): DiscoveryCandidate
    {
        return DiscoveryCandidate::create(['youtube_channel_id' => $channelId, 'name' => $name]);
    }

    public function testSearchQueuesOnlyChannelsItHasNotSeen(): void
    {
        $this->createArtist(['name' => 'Known Artist', 'youtube_id' => 'UCknown']);
        $spotifyArtist = $this->createArtist(['name' => 'Known Elsewhere', 'spotify_id' => 'sp']);
        (new ArtistSite())->forceFill(['artist_id' => $spotifyArtist->id, 'type' => 'youtube', 'external_id' => 'UCsite', 'url' => 'u'])->save();
        $this->queue('UCqueued', 'Queued Before');

        $this->youtube->searches['solo piano original'] = [
            FakeYouTube::video('s0000000001', 'Morning Light', 200, 'UCnew', 'Dana Hart'),
            FakeYouTube::video('s0000000002', 'Evening Light', 220, 'UCnew', 'Dana Hart'),        // same channel twice
            FakeYouTube::video('s0000000003', 'A Piece', 200, 'UCknown', 'Known Artist'),
            FakeYouTube::video('s0000000004', 'A Piece', 200, 'UCsite', 'Known Elsewhere'),
            FakeYouTube::video('s0000000005', 'A Piece', 200, 'UCqueued', 'Queued Before'),
            FakeYouTube::video('s0000000006', '10 Hours of Rain Piano', 36000, 'UCmill', 'Sleep Mill'),
            FakeYouTube::video('s0000000007', 'Piano Tutorial', 300, 'UCteach', 'Teacher'),
            FakeYouTube::video('s0000000008', 'Label Release', 200, 'UCtopic', 'Elan Voss - Topic'),
        ];

        $this->artisan('music:discover', ['--query' => ['solo piano original'], '--search-only' => true])
            ->expectsOutputToContain('2 new channel(s) queued');

        $this->assertSame(['Dana Hart', 'Elan Voss'], DiscoveryCandidate::where('status', 'pending')
            ->where('found_via', 'solo piano original')->orderBy('id')->pluck('name')->all());
        $this->assertSame([], $this->listenedTo);
    }

    public function testAPianoChannelSpotifyDoesNotKnowIsAddedFromYouTube(): void
    {
        $this->channel('UCdana', 'Dana Hart', 8);
        $candidate = $this->queue('UCdana', 'Dana Hart');

        $this->artisan('music:discover')
            ->expectsOutputToContain('Dana Hart: imported from YouTube (8 tracks, 8 published)')
            ->expectsOutputToContain('Listened to 1: 1 accepted');

        $artist = Artist::where('youtube_id', 'UCdana')->first();
        $this->assertSame('Dana Hart', $artist->name);
        $this->assertNull($artist->spotify_id);
        $this->assertSame('https://yt3.example/avatar.jpg', $artist->image_url);
        $this->assertSame(['solo'], \DB::table('artist_tags')->where('artist_id', $artist->id)->pluck('tag')->all());

        $album = Album::where('youtube_id', 'UCdana')->first();
        $this->assertSame(8, (int) $album->total_tracks);
        $this->assertSame(8, Track::where('artist_id', $artist->id)->where('is_usable', 1)->count());
        $this->assertSame(range(1, 8), Track::where('album_id', $album->id)->orderBy('track_number')->pluck('track_number')->all());

        $candidate->refresh();
        $this->assertSame('accepted', $candidate->status);
        $this->assertSame($artist->id, (int) $candidate->artist_id);
        $this->assertCount(4, $candidate->samples);
        $this->assertSame('accept', $candidate->samples[0]['verdict']);
    }

    public function testAChannelThatSingsIsRejectedAndNothingIsAdded(): void
    {
        $this->channel('UCsinger', 'Piano & Voice', 8);
        $candidate = $this->queue('UCsinger', 'Piano & Voice');
        $this->fakeAnalyzer([], 'vocals');

        $this->artisan('music:discover')->expectsOutputToContain('rejected (vocals detected in 4 of 4 sampled tracks)');

        $this->assertSame('rejected', $candidate->fresh()->status);
        $this->assertSame(0, Artist::count());
        $this->assertCount(4, $this->listenedTo); // only the sample was downloaded

        $this->fakeAnalyzer();
        $this->artisan('music:discover')->expectsOutputToContain('No channels waiting');
    }

    public function testOneSungVideoInFourIsEnoughToHoldANewChannelForReview(): void
    {
        // Sample of four out of eight is videos 1, 3, 6 and 8. Two fail: under the 75% bar.
        $this->channel('UCmixed', 'Mixed Bag', 8);
        $candidate = $this->queue('UCmixed', 'Mixed Bag');
        $this->fakeAnalyzer(['chanvid0003' => 'vocals', 'chanvid0006' => 'unsure']);

        $this->artisan('music:discover');
        $this->assertSame('review', $candidate->fresh()->status);
        $this->assertSame(0, Artist::count());

        $this->artisan('music:discover', ['--status' => true])->expectsOutputToContain('Mixed Bag');

        // A person listens and approves. Each track is still judged on its own.
        $this->artisan('music:discover', ['--approve' => [$candidate->id]])->expectsOutputToContain('Added Mixed Bag');
        $artist = Artist::where('youtube_id', 'UCmixed')->first();
        $this->assertSame(6, Track::where('artist_id', $artist->id)->where('is_usable', 1)->count());
        $this->assertSame(2, Track::where('artist_id', $artist->id)->where('is_usable', 0)->count());
        $this->assertSame('accepted', $candidate->fresh()->status);
    }

    public function testAChannelWithTooFewTracksIsRejectedWithoutListening(): void
    {
        $this->channel('UCsmall', 'Two Uploads', 2);
        $candidate = $this->queue('UCsmall', 'Two Uploads');

        $this->artisan('music:discover');

        $this->assertSame('rejected', $candidate->fresh()->status);
        $this->assertSame('only 2 track-length video(s)', $candidate->fresh()->reason);
        $this->assertSame([], $this->listenedTo);
    }

    public function testSpotifyIsCheckedFirstAndItsCatalogueIsUsedWhenItMatches(): void
    {
        $this->channel('UCelan', 'Elan Voss', 8);
        $candidate = $this->queue('UCelan', 'Elan Voss');
        $this->spotify->artists['Elan Voss'] = (object) ['id' => 'spElan', 'name' => 'Elan Voss',
            'images' => [(object) ['url' => 'https://i.scdn.example/elan.jpg']]];
        $this->spotify->albums['spElan'] = [FakeSpotify::album('spAlb', 'Still Water', 3)];
        foreach ([1, 2, 3] as $n) {
            $this->spotify->tracks['spAlb'][] = FakeSpotify::track("spE$n", "Water $n", $n);
            $this->youtube->uploads["Elan Voss|Water $n"] = FakeYouTube::video("topicvid00$n", "Water $n", 200, 'UCelanTopic', 'Elan Voss - Topic');
        }

        $this->artisan('music:discover')->expectsOutputToContain('Elan Voss: imported from Spotify (1 albums, 3 tracks published)');

        $artist = Artist::where('spotify_id', 'spElan')->first();
        $this->assertSame('UCelan', $artist->youtube_id);
        $this->assertSame('https://i.scdn.example/elan.jpg', $artist->image_url);
        $this->assertSame(['Water 1', 'Water 2', 'Water 3'], Track::where('artist_id', $artist->id)->orderBy('track_number')->pluck('name')->all());
        $this->assertNull(Album::where('youtube_id', 'UCelan')->first()); // no duplicate import of the uploads
        $this->assertSame($artist->id, (int) $candidate->fresh()->artist_id);
    }

    public function testADifferentSpotifyArtistWithTheSameNameIsNotMistakenForThePianist(): void
    {
        $this->channel('UCsam', 'Sam Reed', 6);
        $this->queue('UCsam', 'Sam Reed');
        // Spotify's "Sam Reed" is a singer-songwriter.
        $this->spotify->artists['Sam Reed'] = (object) ['id' => 'spSam', 'name' => 'Sam Reed', 'images' => []];
        $this->spotify->albums['spSam'] = [FakeSpotify::album('spSongs', 'Songs', 2)];
        foreach ([1, 2] as $n) {
            $this->spotify->tracks['spSongs'][] = FakeSpotify::track("spS$n", "Song $n", $n);
            $this->youtube->uploads["Sam Reed|Song $n"] = FakeYouTube::video("songvid000$n", "Sam Reed - Song $n", 200, 'UCother', 'Sam Reed - Topic');
        }
        $this->fakeAnalyzer(['songvid0001' => 'vocals', 'songvid0002' => 'vocals']);

        $this->artisan('music:discover')->expectsOutputToContain('Sam Reed: imported from YouTube (6 tracks, 6 published)');

        $artist = Artist::where('youtube_id', 'UCsam')->first();
        $this->assertNull($artist->spotify_id);
        $this->assertSame(0, Album::whereNotNull('spotify_id')->count());
        $this->assertSame(6, Track::where('artist_id', $artist->id)->count());
        $this->assertSame(1, Artist::count());
    }

    public function testAChannelOfAnArtistAlreadyInTheCatalogueIsLinkedNotDuplicated(): void
    {
        $existing = $this->createArtist(['name' => 'Ludovico Einaudi', 'spotify_id' => 'spLudo']);
        $this->channel('UCludo', 'Ludovico Einaudi', 8);
        $candidate = $this->queue('UCludo', 'ludovico einaudi');

        $this->artisan('music:discover')->expectsOutputToContain('already in the catalogue');

        $this->assertSame(1, Artist::count());
        $this->assertSame($existing->id, (int) ArtistSite::where('external_id', 'UCludo')->value('artist_id'));
        $this->assertSame($existing->id, (int) $candidate->fresh()->artist_id);
        $this->assertSame([], $this->listenedTo);
    }

    public function testDryRunLeavesTheCandidateQueued(): void
    {
        $this->channel('UCdana', 'Dana Hart', 8);
        $candidate = $this->queue('UCdana', 'Dana Hart');

        $this->artisan('music:discover', ['--dry-run' => true])->expectsOutputToContain('Dana Hart: accepted');

        $this->assertSame('pending', $candidate->fresh()->status);
        $this->assertSame(0, Artist::count());
    }

    public function testOnlySoManyChannelsAreListenedToPerRunAndNewArtistsAreCapped(): void
    {
        config(['analyzer.discovery.max_tracks_per_new_artist' => 5]);
        foreach (['a', 'b', 'c'] as $letter) {
            $this->channel("UC$letter", "Artist $letter", 8, "ch{$letter}vid000");
            $this->queue("UC$letter", "Artist $letter");
        }

        $this->artisan('music:discover', ['--limit' => 2])->expectsOutputToContain('Listened to 2');

        $this->assertSame(2, Artist::count());
        $this->assertSame(1, DiscoveryCandidate::where('status', 'pending')->count());
        $this->assertSame(5, Track::where('artist_id', Artist::first()->id)->count());
    }
}
