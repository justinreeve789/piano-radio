<?php

namespace Tests\Unit\Analysis;

use App\Services\Analysis\SpotifyCatalog;
use SpotifyWebAPI\SpotifyWebAPI;
use SpotifyWebAPI\SpotifyWebAPIException;
use Tests\TestCase;

class SpotifyCatalogTest extends TestCase
{
    /** A catalogue whose Spotify client is replaced by $api. */
    private function catalog(SpotifyWebAPI $api): SpotifyCatalog
    {
        return new class($api) extends SpotifyCatalog {
            public function __construct(private SpotifyWebAPI $fake)
            {
            }

            protected function api(): SpotifyWebAPI
            {
                return $this->fake;
            }
        };
    }

    public function testAClosedEndpointIsRememberedSoWeStopAsking(): void
    {
        $api = $this->createMock(SpotifyWebAPI::class);
        $api->expects($this->once())->method('getAudioFeatures')
            ->willThrowException(new SpotifyWebAPIException('Forbidden', 403));
        $catalog = $this->catalog($api);

        $this->assertTrue($catalog->audioFeaturesAvailable());
        $this->assertNull($catalog->audioFeatures('a'));
        $this->assertFalse($catalog->audioFeaturesAvailable());
        $this->assertNull($catalog->audioFeatures('b')); // no second request (expects once)

        $this->travel(config('analyzer.spotify.retry_after_days') + 1)->days();
        $this->assertTrue($catalog->audioFeaturesAvailable()); // tries again after a month
    }

    public function testATemporaryErrorDoesNotCloseTheDoor(): void
    {
        $api = $this->createStub(SpotifyWebAPI::class);
        $api->method('getAudioFeatures')->willThrowException(new SpotifyWebAPIException('Server error', 502));
        $catalog = $this->catalog($api);

        $this->assertNull($catalog->audioFeatures('a'));
        $this->assertTrue($catalog->audioFeaturesAvailable());
    }

    public function testFeaturesAreReturnedAndEmptyAnalysesAreNull(): void
    {
        $api = $this->createStub(SpotifyWebAPI::class);
        $api->method('getAudioFeatures')->willReturnOnConsecutiveCalls(
            (object) ['tempo' => 80.0, 'energy' => 0.2, 'key' => 5],
            (object) ['tempo' => null, 'energy' => null],
        );
        $catalog = $this->catalog($api);

        $this->assertSame(80.0, $catalog->audioFeatures('a')['tempo']);
        $this->assertNull($catalog->audioFeatures('b'));
    }

    public function testItCanBeSwitchedOffInConfig(): void
    {
        config(['analyzer.spotify.audio_features' => false]);
        $api = $this->createMock(SpotifyWebAPI::class);
        $api->expects($this->never())->method('getAudioFeatures');
        $this->assertNull($this->catalog($api)->audioFeatures('a'));
    }

    public function testArtistsMatchOnExactNameOnly(): void
    {
        $api = $this->createStub(SpotifyWebAPI::class);
        $api->method('search')->willReturn((object) ['artists' => (object) ['items' => [
            (object) ['id' => '1', 'name' => 'Yann Tiersen Tribute Band'],
            (object) ['id' => '2', 'name' => 'YANN  TIERSEN'],
        ]]]);
        $catalog = $this->catalog($api);

        $this->assertSame('2', $catalog->findArtist('Yann Tiersen')->id);
        $this->assertNull($catalog->findArtist('Yann'));
    }

    public function testTracksMatchOnArtistTitleAndLength(): void
    {
        $api = $this->createStub(SpotifyWebAPI::class);
        $track = fn ($id, $name, $artist, $ms) => (object) ['id' => $id, 'name' => $name, 'duration_ms' => $ms,
                                                            'artists' => [(object) ['name' => $artist]]];
        $api->method('search')->willReturn((object) ['tracks' => (object) ['items' => [
            $track('live', 'Silhouettes', "Jacob's Piano", 400000),
            $track('other', 'Silhouettes', 'Someone Else', 373000),
            $track('right', 'Silhouettes', "Jacob's Piano", 374500),
        ]]]);

        $this->assertSame('right', $this->catalog($api)->findTrack("Jacob's Piano", 'Silhouettes', 373000)->id);
        $this->assertNull($this->catalog($api)->findTrack("Jacob's Piano", 'Silhouettes', 200000));
    }

    public function testEveryPageOfAnArtistsAlbumsIsRead(): void
    {
        $api = $this->createStub(SpotifyWebAPI::class);
        $page = fn (int $count, bool $more) => (object) [
            'items' => array_map(fn ($i) => (object) ['id' => uniqid()], range(1, $count)),
            'next' => $more ? 'https://api.spotify.com/next' : null,
        ];
        $api->method('getArtistAlbums')->willReturnOnConsecutiveCalls($page(50, true), $page(50, true), $page(7, false));

        $this->assertCount(107, $this->catalog($api)->artistAlbums('a'));
    }

    public function testNamesAreComparedWithoutCaseAccentsOrPunctuation(): void
    {
        $this->assertSame(SpotifyCatalog::normalize('Ólafur Arnalds'), SpotifyCatalog::normalize('olafur  arnalds!'));
        $this->assertSame('jacobspiano', SpotifyCatalog::normalize("Jacob's Piano"));
        // Names in other scripts keep their letters rather than all collapsing to nothing.
        $this->assertSame('坂本龍一', SpotifyCatalog::normalize('坂本 龍一'));
        $this->assertNotSame(SpotifyCatalog::normalize('坂本龍一'), SpotifyCatalog::normalize('久石譲'));
    }
}
