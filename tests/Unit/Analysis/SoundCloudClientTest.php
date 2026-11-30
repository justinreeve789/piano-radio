<?php

namespace Tests\Unit\Analysis;

use App\Services\Crawl\SoundCloudClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * SoundCloudClient against canned api-v2 responses (shaped like the real ones).
 */
class SoundCloudClientTest extends TestCase
{
    private const ID = 'abcdefghijklmnopqrstuvwxyz123456';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.soundcloud.client_id' => self::ID]);
        Cache::flush();
    }

    private static function apiTrack(int $id, string $title, array $extra = []): array
    {
        return array_merge([
            'kind' => 'track', 'id' => $id, 'title' => $title, 'duration' => 201500, 'full_duration' => 201500,
            'policy' => 'ALLOW', 'streamable' => true, 'embeddable_by' => 'all', 'sharing' => 'public', 'state' => 'finished',
            'permalink_url' => 'https://soundcloud.com/ada-keys/' . strtolower(str_replace(' ', '-', $title)),
            'artwork_url' => 'https://i1.sndcdn.com/artworks-' . $id . '-large.jpg', 'description' => 'Solo piano',
            'user_id' => 1001, 'user' => ['id' => 1001, 'username' => 'Ada Keys'], 'genre' => 'Piano',
            'created_at' => '2026-05-01T10:00:00Z', 'publisher_metadata' => ['isrc' => 'QZ0000000' . $id],
        ], $extra);
    }

    public function testResolvesAProfileLinkAndItsSubPages(): void
    {
        Http::fake(['api-v2.soundcloud.com/resolve*' => Http::response([
            'kind' => 'user', 'id' => 1001, 'username' => 'Ada Keys', 'permalink' => 'ada-keys',
            'permalink_url' => 'https://soundcloud.com/ada-keys', 'avatar_url' => 'https://i1.sndcdn.com/avatars-x-large.jpg',
        ])]);

        $found = (new SoundCloudClient())->resolve('soundcloud.com/ada-keys/tracks');

        $this->assertSame('user', $found['kind']);
        $this->assertSame(['id' => '1001', 'name' => 'Ada Keys', 'permalink' => 'ada-keys',
                           'url' => 'https://soundcloud.com/ada-keys',
                           'image_url' => 'https://i1.sndcdn.com/avatars-x-t500x500.jpg'], $found['user']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'resolve')
            && $r['url'] === 'https://soundcloud.com/ada-keys' && $r['client_id'] === self::ID);
    }

    public function testAUnknownLinkResolvesToNull(): void
    {
        Http::fake(['api-v2.soundcloud.com/*' => Http::response(['errors' => []], 404)]);
        $this->assertNull((new SoundCloudClient())->resolve('https://soundcloud.com/nobody-here'));
    }

    public function testTracksAreMarkedUnplayableWhenOnlyAPreviewOrNoEmbedIsAllowed(): void
    {
        $this->assertNull(SoundCloudClient::unplayableReason(self::apiTrack(1, 'Fine')));
        $this->assertNull(SoundCloudClient::unplayableReason(self::apiTrack(1, 'Ads', ['policy' => 'MONETIZE'])));
        $this->assertSame('only a 30-second preview is public',
            SoundCloudClient::unplayableReason(self::apiTrack(1, 'Label release', ['policy' => 'SNIP', 'duration' => 30000])));
        $this->assertSame('blocked in this country', SoundCloudClient::unplayableReason(self::apiTrack(1, 'x', ['policy' => 'BLOCK'])));
        $this->assertSame('embedding is turned off', SoundCloudClient::unplayableReason(self::apiTrack(1, 'x', ['embeddable_by' => 'me'])));
        $this->assertSame('private', SoundCloudClient::unplayableReason(self::apiTrack(1, 'x', ['sharing' => 'private'])));
        $this->assertSame('not streamable', SoundCloudClient::unplayableReason(self::apiTrack(1, 'x', ['streamable' => false])));
    }

    public function testATrackHasTheSameShapeAsAYouTubeVideo(): void
    {
        Http::fake(['api-v2.soundcloud.com/resolve*' => Http::response(self::apiTrack(55, 'Night Piece'))]);

        $track = (new SoundCloudClient())->resolve('https://soundcloud.com/ada-keys/night-piece')['track'];

        $this->assertSame('55', $track['id']);
        $this->assertSame('Night Piece', $track['title']);
        $this->assertSame(202, $track['duration']);
        $this->assertSame(201500, $track['duration_ms']);
        $this->assertSame('Ada Keys', $track['channel']);
        $this->assertSame('1001', $track['channel_id']);
        $this->assertSame('QZ000000055', $track['isrc']);
        $this->assertSame('https://i1.sndcdn.com/artworks-55-t500x500.jpg', $track['image_url']);
        $this->assertTrue($track['playable']);
    }

    public function testAPlaylistsBareTrackIdsAreFetchedAndKeptInOrder(): void
    {
        Http::fake([
            'api-v2.soundcloud.com/playlists/77*' => Http::response([
                'kind' => 'playlist', 'id' => 77, 'title' => 'Night Pieces', 'is_album' => true, 'user_id' => 1001,
                'permalink_url' => 'https://soundcloud.com/ada-keys/sets/night-pieces', 'artwork_url' => null,
                'release_date' => '2026-04-01T00:00:00Z', 'track_count' => 3,
                'tracks' => [self::apiTrack(1, 'One'), ['id' => 2, 'kind' => 'track', 'policy' => 'ALLOW'], ['id' => 3, 'kind' => 'track', 'policy' => 'SNIP']],
            ]),
            // The bulk endpoint answers in its own order.
            'api-v2.soundcloud.com/tracks?*' => Http::response([
                self::apiTrack(3, 'Three', ['policy' => 'SNIP']), self::apiTrack(2, 'Two'),
            ]),
        ]);

        $playlist = (new SoundCloudClient())->playlist('77');

        $this->assertSame('Night Pieces', $playlist['title']);
        $this->assertTrue($playlist['is_album']);
        $this->assertSame('2026-04-01', $playlist['release_date']);
        $this->assertSame('1001', $playlist['user_id']);
        $this->assertSame(['One', 'Two', 'Three'], array_column($playlist['tracks'], 'title'));
        $this->assertSame([true, true, false], array_column($playlist['tracks'], 'playable'));
        // No artwork of its own: the first track's.
        $this->assertSame('https://i1.sndcdn.com/artworks-1-t500x500.jpg', $playlist['image_url']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/tracks?') && $r['ids'] === '2,3');
    }

    public function testListingsFollowNextHref(): void
    {
        Http::fake([
            'api-v2.soundcloud.com/users/1001/tracks?offset=2*' => Http::response([
                'collection' => [self::apiTrack(3, 'Three')], 'next_href' => null,
            ]),
            'api-v2.soundcloud.com/users/1001/tracks*' => Http::response([
                'collection' => [self::apiTrack(1, 'One'), self::apiTrack(2, 'Two')],
                'next_href' => 'https://api-v2.soundcloud.com/users/1001/tracks?offset=2&limit=2',
            ]),
        ]);

        $tracks = (new SoundCloudClient())->userTracks('1001', 3);

        $this->assertSame(['One', 'Two', 'Three'], array_column($tracks, 'title'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'offset=2') && $r['client_id'] === self::ID);
    }

    public function testWithoutAConfiguredIdTheWebsitesIdIsReadAndCached(): void
    {
        config(['services.soundcloud.client_id' => null]);
        Http::fake([
            'soundcloud.com/' => Http::response('<html><script crossorigin src="https://a-v2.sndcdn.com/assets/1.js"></script>'
                . '<script crossorigin src="https://a-v2.sndcdn.com/assets/2.js"></script></html>'),
            'a-v2.sndcdn.com/assets/2.js' => Http::response('var a={client_id:"' . self::ID . '",env:"production"}'),
            'a-v2.sndcdn.com/assets/1.js' => Http::response('nothing here'),
            'api-v2.soundcloud.com/users/1001' . '*' => Http::response(['kind' => 'user', 'id' => 1001, 'username' => 'Ada Keys']),
        ]);

        $this->assertSame('Ada Keys', (new SoundCloudClient())->user('1001')['name']);
        $this->assertSame(self::ID, Cache::get('soundcloud.client_id'));

        // A second client uses the cached id without reading the website again.
        (new SoundCloudClient())->user('1001');
        Http::assertSentCount(4);
    }

    public function testAnExpiredIdIsReplacedAndTheRequestRetried(): void
    {
        config(['services.soundcloud.client_id' => 'expiredexpiredexpiredexpired1234']);
        Http::fake([
            'soundcloud.com/' => Http::response('<script src="https://a-v2.sndcdn.com/assets/9.js"></script>'),
            'a-v2.sndcdn.com/assets/9.js' => Http::response('{client_id:"' . self::ID . '"}'),
            'api-v2.soundcloud.com/*' => function (Request $request) {
                return $request['client_id'] === self::ID
                    ? Http::response(['kind' => 'user', 'id' => 1001, 'username' => 'Ada Keys'])
                    : Http::response('', 401);
            },
        ]);

        $this->assertSame('Ada Keys', (new SoundCloudClient())->user('1001')['name']);
    }

    public function testOtherFailuresAreErrors(): void
    {
        Http::fake(['api-v2.soundcloud.com/*' => Http::response('', 400)]);
        $this->expectException(\RuntimeException::class);
        (new SoundCloudClient())->user('1001');
    }

    public function testFindTrackWantsTheArtistTitleAndLength(): void
    {
        Http::fake(['api-v2.soundcloud.com/search/tracks*' => Http::response(['collection' => [
            self::apiTrack(1, 'Night Piece (preview)', ['policy' => 'SNIP', 'duration' => 30000]),
            self::apiTrack(2, 'Night Piece', ['duration' => 150000]),             // wrong length
            self::apiTrack(3, 'Night Piece', ['user' => ['id' => 9, 'username' => 'Someone Else'], 'description' => '']),
            self::apiTrack(4, 'Ada Keys - Night Piece'),
        ]])]);

        $found = (new SoundCloudClient())->findTrack('Ada Keys', 'Night Piece', 200000);

        $this->assertSame('4', $found['id']);
    }

    public function testRecognisesSoundCloudLinks(): void
    {
        $this->assertTrue(SoundCloudClient::isSoundCloudUrl('https://soundcloud.com/ada-keys'));
        $this->assertTrue(SoundCloudClient::isSoundCloudUrl('soundcloud.com/ada-keys/sets/x'));
        $this->assertTrue(SoundCloudClient::isSoundCloudUrl('https://on.soundcloud.com/AbCd'));
        $this->assertFalse(SoundCloudClient::isSoundCloudUrl('https://www.youtube.com/watch?v=x'));
        $this->assertSame('https://api.soundcloud.com/tracks/55', SoundCloudClient::trackUrl('55'));
    }
}
