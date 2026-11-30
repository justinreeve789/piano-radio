import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createYouTubePlayer } from '../../resources/js/radio/youtube-player.mjs';

// Just enough of Plyr's API, with a YouTube embed that behaves like Plyr leaves it after a
// seek on a video that hasn't played yet: muted.
class FakePlyr {
    static instances = [];

    constructor(target, options) {
        this.target = target;
        this.options = options;
        this.handlers = {};
        this.sources = [];
        this.muted = false;
        this.paused = true;
        this.volume = 1;
        this.currentTime = 0;
        this.embed = {
            muted: false,
            isMuted() { return this.muted; },
            mute() { this.muted = true; },
            unMute() { this.muted = false; },
        };
        FakePlyr.instances.push(this);
    }

    on(name, fn) { this.handlers[name] = fn; }
    emit(name) { this.handlers[name](); }
    set source(value) { this.sources.push(value); }
    play() { this.paused = false; }
    pause() { this.paused = true; }
}

function fakeTarget() {
    return {
        attributes: {},
        setAttribute(name, value) { this.attributes[name] = value; },
    };
}

test('Plyr is created with the first video, not a placeholder', () => {
    FakePlyr.instances = [];
    const target = fakeTarget();
    const player = createYouTubePlayer(target, {}, FakePlyr);

    assert.equal(FakePlyr.instances.length, 0);
    player.load('aaaaaaaaaaa');
    assert.equal(FakePlyr.instances.length, 1);
    assert.equal(target.attributes['data-plyr-provider'], 'youtube');
    assert.equal(target.attributes['data-plyr-embed-id'], 'aaaaaaaaaaa');

    player.load('bbbbbbbbbbb');
    assert.equal(FakePlyr.instances.length, 1);
    assert.deepEqual(FakePlyr.instances[0].sources, [
        { type: 'video', sources: [{ src: 'bbbbbbbbbbb', provider: 'youtube' }] },
    ]);
});

test('calls before the first video do nothing', () => {
    const player = createYouTubePlayer(fakeTarget(), {}, FakePlyr);
    assert.equal(player.play(), undefined);
    player.pause();
    player.seek(10);
    player.setVolume(0.5);
    assert.equal(player.currentTime(), 0);
    assert.equal(player.isPaused(), true);
});

test('play() unmutes a video that Plyr muted while seeking', () => {
    FakePlyr.instances = [];
    const player = createYouTubePlayer(fakeTarget(), {}, FakePlyr);
    player.load('aaaaaaaaaaa');
    const plyr = FakePlyr.instances[0];

    plyr.embed.mute(); // what Plyr does when seeking an unstarted YouTube video
    player.play();
    assert.equal(plyr.embed.isMuted(), false);
});

test('play() leaves the video muted when the player itself is muted', () => {
    FakePlyr.instances = [];
    const player = createYouTubePlayer(fakeTarget(), {}, FakePlyr);
    player.load('aaaaaaaaaaa');
    const plyr = FakePlyr.instances[0];

    plyr.muted = true;
    plyr.embed.mute();
    player.play();
    assert.equal(plyr.embed.isMuted(), true);
});

test('the volume is applied again whenever a new video is ready', () => {
    FakePlyr.instances = [];
    const ready = [];
    const player = createYouTubePlayer(fakeTarget(), { onReady: () => ready.push(true) }, FakePlyr);
    player.setVolume(0.4);
    player.load('aaaaaaaaaaa');
    const plyr = FakePlyr.instances[0];

    plyr.volume = 1; // e.g. reset while the embed was rebuilt
    plyr.emit('ready');
    assert.equal(plyr.volume, 0.4);
    assert.equal(ready.length, 1);
});

test('player events are forwarded, with the YouTube error code', () => {
    FakePlyr.instances = [];
    const calls = [];
    const player = createYouTubePlayer(fakeTarget(), {
        onTimeUpdate: () => calls.push('timeupdate'),
        onEnded: () => calls.push('ended'),
        onError: (code) => calls.push(['error', code]),
    }, FakePlyr);
    player.load('aaaaaaaaaaa');
    const plyr = FakePlyr.instances[0];

    plyr.emit('timeupdate');
    plyr.emit('ended');
    plyr.media = { error: { code: 150 } };
    plyr.emit('error');
    assert.deepEqual(calls, ['timeupdate', 'ended', ['error', 150]]);
});
