import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createSourcePlayer } from '../../resources/js/radio/source-player.mjs';
import { PLAYER_UNAVAILABLE } from '../../resources/js/radio/station.mjs';

function fakePlayer(name, log) {
    return (handlers) => ({
        handlers,
        position: 0,
        load(id) { log.push([name, 'load', id]); },
        play() { log.push([name, 'play']); return name; },
        pause() { log.push([name, 'pause']); },
        seek(p) { log.push([name, 'seek', p]); },
        currentTime() { return name === 'youtube' ? 1 : 2; },
        isPaused() { return name === 'youtube'; },
        setVolume(v) { log.push([name, 'volume', v]); },
        destroy() { log.push([name, 'destroy']); },
    });
}

function setup() {
    const log = [];
    const events = [];
    const switches = [];
    const player = createSourcePlayer(
        { youtube: fakePlayer('youtube', log), soundcloud: fakePlayer('soundcloud', log) },
        {
            onReady: () => events.push('ready'),
            onTimeUpdate: () => events.push('time'),
            onEnded: () => events.push('ended'),
            onError: (code) => events.push(['error', code]),
        },
        (type) => switches.push(type),
    );
    return { player, log, events, switches };
}

test('each source goes to its own player, and the other one is paused', () => {
    const { player, log, switches } = setup();

    player.load('yt1', 'youtube');
    player.load('555', 'soundcloud');
    player.load('556', 'soundcloud');
    player.load('yt2');

    assert.deepEqual(log, [
        ['youtube', 'load', 'yt1'],
        ['youtube', 'pause'], ['soundcloud', 'load', '555'],
        ['soundcloud', 'load', '556'],
        ['soundcloud', 'pause'], ['youtube', 'load', 'yt2'],
    ]);
    assert.deepEqual(switches, ['youtube', 'soundcloud', 'youtube']);
});

test('calls go to the active player', () => {
    const { player, log } = setup();
    assert.equal(player.currentTime(), 0);
    assert.equal(player.isPaused(), true);
    assert.equal(player.play(), undefined);

    player.load('555', 'soundcloud');
    log.length = 0;
    assert.equal(player.play(), 'soundcloud');
    player.seek(30);
    player.setVolume(0.9);
    player.pause();
    assert.equal(player.currentTime(), 2);
    assert.equal(player.isPaused(), false);
    assert.deepEqual(log, [['soundcloud', 'play'], ['soundcloud', 'seek', 30], ['soundcloud', 'volume', 0.9], ['soundcloud', 'pause']]);
});

test('only the active player\'s events reach the station', () => {
    const { player, events } = setup();
    player.load('yt1', 'youtube');
    const youtube = player.player('youtube');
    const soundcloud = player.player('soundcloud');

    player.load('555', 'soundcloud');
    youtube.handlers.onEnded();        // a late "ended" from the video before
    youtube.handlers.onTimeUpdate();
    soundcloud.handlers.onReady();
    soundcloud.handlers.onTimeUpdate();
    soundcloud.handlers.onError(null);

    assert.deepEqual(events, ['ready', 'time', ['error', null]]);
});

test('a source type with no player is reported as unplayable here', () => {
    const { player, events, log } = setup();
    player.load('yt1', 'youtube');
    player.load('x', 'bandcamp');
    assert.deepEqual(events, [['error', PLAYER_UNAVAILABLE]]);
    assert.deepEqual(log.at(-1), ['youtube', 'pause']);
    assert.equal(player.active, null);
});

test('destroy destroys every player', () => {
    const { player, log } = setup();
    player.destroy();
    assert.deepEqual(log, [['youtube', 'destroy'], ['soundcloud', 'destroy']]);
});
