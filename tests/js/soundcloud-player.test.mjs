import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createSoundCloudPlayer, widgetUrl } from '../../resources/js/radio/soundcloud-player.mjs';
import { PLAYER_UNAVAILABLE } from '../../resources/js/radio/station.mjs';

// Just enough of SoundCloud's widget API (w.soundcloud.com/player/api.js). Like the real one,
// seekTo() is ignored until the sound has started playing, and load() fires READY again.
function fakeSC() {
    const widgets = [];
    const Events = { READY: 'ready', PLAY: 'play', PAUSE: 'pause', PLAY_PROGRESS: 'playProgress', FINISH: 'finish', ERROR: 'error' };
    function Widget(iframe) {
        const widget = {
            iframe,
            handlers: {},
            calls: [],
            playing: false,
            position: 0,
            bind(event, fn) { (this.handlers[event] = this.handlers[event] || []).push(fn); },
            emit(event, data) { (this.handlers[event] || []).forEach((fn) => fn(data)); },
            load(url, options) { this.calls.push(['load', url]); this.options = options; this.playing = false; this.position = 0; },
            play() { this.calls.push(['play']); this.playing = true; },
            pause() { this.calls.push(['pause']); this.playing = false; },
            seekTo(ms) {
                this.calls.push(['seekTo', ms]);
                if (this.playing) {
                    this.position = ms;
                }
            },
            setVolume(v) { this.calls.push(['setVolume', v]); },
            progress(ms) { this.position = ms ?? this.position; this.emit('playProgress', { currentPosition: this.position }); },
        };
        widgets.push(widget);
        return widget;
    }
    Widget.Events = Events;
    return { Widget, widgets };
}

function fakeContainer() {
    const children = [];
    const doc = {
        createElement: () => ({
            attributes: {},
            setAttribute(name, value) { this.attributes[name] = value; },
            get parentNode() { return children.includes(this) ? container : null; },
        }),
    };
    const container = {
        ownerDocument: doc,
        children,
        appendChild(child) { children.push(child); },
        removeChild(child) { children.splice(children.indexOf(child), 1); },
    };
    return container;
}

function setup() {
    const SC = fakeSC();
    const container = fakeContainer();
    const events = [];
    const player = createSoundCloudPlayer(container, {
        onReady: () => events.push('ready'),
        onTimeUpdate: () => events.push('time'),
        onEnded: () => events.push('ended'),
        onError: (code) => events.push(['error', code]),
    }, () => SC);
    return { SC, container, events, player, widget: () => SC.widgets[SC.widgets.length - 1] };
}

test('the widget is created with the first track, by id, without autoplay', () => {
    const { SC, container, player } = setup();
    assert.equal(SC.widgets.length, 0);

    player.load('123');

    assert.equal(container.children.length, 1);
    const iframe = container.children[0];
    assert.equal(iframe.src, widgetUrl('123'));
    assert.match(iframe.src, /url=https%3A%2F%2Fapi\.soundcloud\.com%2Ftracks%2F123/);
    assert.match(iframe.src, /auto_play=false/);
    assert.equal(iframe.attributes.allow, 'autoplay; encrypted-media');

    player.load('456');
    assert.equal(SC.widgets.length, 1);
    assert.deepEqual(SC.widgets[0].calls[0], ['load', 'https://api.soundcloud.com/tracks/456']);
    assert.equal(SC.widgets[0].options.auto_play, false);
});

test('ready is reported once per track, from READY or the load callback', () => {
    const { events, player, widget } = setup();
    player.load('123');
    widget().emit('ready');
    assert.deepEqual(events, ['ready']);

    player.load('456');
    widget().emit('ready');            // the widget fires READY again after load()
    widget().options.callback();       // and load()'s callback
    assert.deepEqual(events, ['ready', 'ready']);
});

test('position and paused state come from the widget\'s events', () => {
    const { events, player, widget } = setup();
    player.load('123');
    widget().emit('ready');
    assert.equal(player.isPaused(), true);

    player.play();
    widget().progress(12500);
    assert.equal(player.currentTime(), 12.5);
    assert.equal(player.isPaused(), false);
    assert.equal(events.at(-1), 'time');

    widget().emit('pause');
    assert.equal(player.isPaused(), true);
    widget().emit('finish');
    assert.equal(events.at(-1), 'ended');
});

test('progress from the previous track is ignored until the next one is ready', () => {
    const { events, player, widget } = setup();
    player.load('123');
    widget().emit('ready');
    player.play();
    widget().progress(100000);

    player.load('456');
    events.length = 0;
    widget().progress(101000);
    widget().emit('finish');

    assert.deepEqual(events, []);
    assert.equal(player.currentTime(), 0);
});

test('a seek before playback starts is repeated once the sound is playing', () => {
    const { player, widget } = setup();
    player.load('123');
    widget().emit('ready');

    player.seek(42);   // ignored by the widget: not playing yet
    player.play();
    widget().progress(0);

    assert.deepEqual(widget().calls.filter((c) => c[0] === 'seekTo'), [['seekTo', 42000], ['seekTo', 42000]]);
    assert.equal(player.currentTime(), 42);

    // Once it has taken, progress is believed again.
    widget().progress(43000);
    assert.equal(player.currentTime(), 43);
    assert.equal(widget().calls.filter((c) => c[0] === 'seekTo').length, 2);
});

test('a seek while playing is not repeated', () => {
    const { player, widget } = setup();
    player.load('123');
    widget().emit('ready');
    player.play();
    widget().progress(1000);

    player.seek(80);
    widget().progress(80500);

    assert.equal(widget().calls.filter((c) => c[0] === 'seekTo').length, 1);
});

test('volume is set in the widget\'s 0-100 scale once it is ready', () => {
    const { player, widget } = setup();
    player.setVolume(0.9);
    player.load('123');
    assert.deepEqual(widget().calls.filter((c) => c[0] === 'setVolume'), []);

    widget().emit('ready');
    assert.deepEqual(widget().calls.filter((c) => c[0] === 'setVolume'), [['setVolume', 90]]);
});

test('calls before the widget is ready do nothing', () => {
    const { player, widget } = setup();
    player.play();
    player.seek(10);
    player.load('123');
    player.play();
    player.seek(10);
    assert.deepEqual(widget().calls, []);
});

test('widget errors are passed on', () => {
    const { events, player, widget } = setup();
    player.load('123');
    widget().emit('error');
    assert.deepEqual(events, [['error', null]]);
});

test('without the widget script the track is reported as unplayable here, not broken', () => {
    const events = [];
    const player = createSoundCloudPlayer(fakeContainer(), { onError: (code) => events.push(code) }, () => undefined);
    player.load('123');
    assert.deepEqual(events, [PLAYER_UNAVAILABLE]);
});

test('destroy removes the iframe', () => {
    const { container, player } = setup();
    player.load('123');
    player.destroy();
    assert.equal(container.children.length, 0);
});
