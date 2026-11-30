import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PLAYER_UNAVAILABLE, RadioStation } from '../../resources/js/radio/station.mjs';
import { scheduledLength, sourceOf, videoEnd, videoStart } from '../../resources/js/radio/schedule.mjs';
import { FakePlayer, FakeTime, flush, sourceTrack, track } from './helpers.mjs';

// The schedule as it comes now: each track names its own source (YouTube or SoundCloud).

function schedule(currentSeconds, tracks) {
    return { current_seconds: currentSeconds, date: '2026-11-30', current_track: tracks[0], next_tracks: tracks.slice(1), previous_tracks: [] };
}

function setup(response) {
    const time = new FakeTime();
    const player = new FakePlayer(time);
    const reports = [];
    const station = new RadioStation({
        player,
        nowMs: time.now,
        timers: time.timers,
        fetchSchedule: () => Promise.resolve(response),
        reportFailure: (t) => reports.push(sourceOf(t)),
    });
    player.attach(station);
    async function advance(ms, step = 250) {
        for (let done = 0; done < ms; done += step) {
            time.advance(Math.min(step, ms - done), player);
            await flush();
        }
    }
    return { station, player, reports, advance };
}

const near = (actual, expected, tolerance = 0.3) =>
    assert.ok(Math.abs(actual - expected) <= tolerance, `expected ~${expected}, got ${actual}`);

test('sourceOf reads the source_* fields, or youtube_* from an older response', () => {
    assert.deepEqual(sourceOf(sourceTrack(1, 0, 100)), { type: 'soundcloud', id: '9001' });
    assert.deepEqual(sourceOf(sourceTrack(1, 0, 100, 'youtube')), { type: 'youtube', id: 'yt1' });
    assert.deepEqual(sourceOf(track(1, 0, 100)), { type: 'youtube', id: 'yt1' });
    assert.equal(sourceOf(track(1, 0, 100, { youtube_id: null })), null);
    assert.equal(sourceOf(sourceTrack(1, 0, 100, 'bandcamp')), null);
    assert.equal(sourceOf(sourceTrack(1, 0, 100, 'soundcloud', { source_id: null })), null);
});

test('trims and lengths come from the track\'s own source', () => {
    const t = sourceTrack(1, 0, 0, 'soundcloud', {
        source_duration_ms: 200000, source_start_ms: 10000, source_end_ms: 190000, source_post_delay_ms: 3000,
        // A YouTube video the server didn't choose (too short, say) mustn't count.
        youtube_duration_ms: 50000, youtube_start_ms: 0,
    });
    assert.equal(videoStart(t), 10);
    assert.equal(videoEnd(t), 190);
    assert.equal(scheduledLength(t), 183);
});

test('a SoundCloud track is loaded into the SoundCloud player and joined in step', async () => {
    const { station, player, advance } = setup(schedule(1000, [sourceTrack(1, 900, 1200)]));

    await station.start();
    await advance(1000);

    assert.deepEqual(player.loads(), ['9001']);
    assert.deepEqual(player.types, ['soundcloud']);
    near(player.seeks()[0], 100.5);
    assert.equal(station.status, 'playing');
});

test('YouTube and SoundCloud tracks follow each other on schedule', async () => {
    const { station, player, advance } = setup(schedule(1190, [
        sourceTrack(1, 900, 1200, 'youtube'),
        sourceTrack(2, 1200, 1500, 'soundcloud'),
        sourceTrack(3, 1500, 1800, 'youtube'),
    ]));

    await station.start();
    await advance(310_500);

    assert.deepEqual(player.loads(), ['yt1', '9002', 'yt3']);
    assert.deepEqual(player.types, ['youtube', 'soundcloud', 'youtube']);
    assert.equal(station.currentTrack.track_id, 3);
});

test('a SoundCloud track that won\'t play is reported by its source', async () => {
    const { station, player, reports, advance } = setup(schedule(10, [sourceTrack(1, 0, 100), sourceTrack(2, 100, 200)]));
    player.broken.add('9001');

    await station.start();
    await advance(31_000);

    assert.deepEqual(reports, [{ type: 'soundcloud', id: '9001' }]);
    assert.equal(station.status, 'unavailable');
});

test('when the listener\'s browser can\'t load a player, the track is skipped and not reported', async () => {
    const { station, player, reports, advance } = setup(schedule(10, [sourceTrack(1, 0, 100), sourceTrack(2, 100, 200, 'youtube')]));
    const load = player.load.bind(player);
    player.load = (id, type) => {
        load(id, type);
        if (type === 'soundcloud') {
            station.onError(PLAYER_UNAVAILABLE);
        }
    };

    await station.start();
    assert.equal(station.status, 'unavailable');
    assert.deepEqual(player.loads(), ['9001']);
    await advance(91_000);

    assert.deepEqual(reports, []);
    assert.deepEqual(player.loads(), ['9001', 'yt2']);
});
