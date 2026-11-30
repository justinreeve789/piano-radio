/*
 * Connects SoundCloud's embedded player (the widget, w.soundcloud.com/player/api.js, which
 * defines window.SC) to RadioStation's player interface:
 *
 *   { load(trackId), play(), pause(), seek(position), currentTime(), isPaused(), setVolume(volume) }
 *
 * The widget's getters answer asynchronously and the station's are synchronous, so the
 * position and paused state are kept from the widget's own events. Like the YouTube player,
 * the widget's iframe is only created when the first track is loaded.
 *
 * handlers: { onReady(), onTimeUpdate(), onEnded(), onError(code) }
 * getSC:    () => window.SC (read when first needed, in case the script loads late)
 */

import { PLAYER_UNAVAILABLE } from './station.mjs';

export const WIDGET_OPTIONS = {
    auto_play: false,
    visual: true,
    show_artwork: true,
    show_user: true,
    show_comments: false,
    show_playcount: false,
    show_reposts: false,
    show_teaser: false,
    hide_related: true,
    buying: false,
    sharing: false,
    download: false,
    single_active: false,
};

/** The URL the widget loads for a track. */
export function trackApiUrl(trackId) {
    return `https://api.soundcloud.com/tracks/${trackId}`;
}

export function widgetUrl(trackId, options = WIDGET_OPTIONS) {
    const params = new URLSearchParams({ url: trackApiUrl(trackId) });
    for (const [key, value] of Object.entries(options)) {
        params.set(key, String(value));
    }
    return `https://w.soundcloud.com/player/?${params.toString()}`;
}

export function createSoundCloudPlayer(container, handlers = {}, getSC = () => globalThis.SC) {
    let iframe = null;
    let widget = null;
    let ready = false;
    let loads = 0;          // which load() the widget's events belong to
    let readyFor = 0;       // the load that has reported ready
    let position = 0;       // seconds, from PLAY_PROGRESS
    let paused = true;
    let volume = null;      // 0..1
    let pendingSeek = null; // seconds; repeated once playback starts if the widget ignored it

    const call = (name, ...args) => {
        if (typeof handlers[name] === 'function') {
            handlers[name](...args);
        }
    };

    const applyVolume = () => {
        if (widget && ready && volume !== null) {
            widget.setVolume(Math.round(volume * 100));
        }
    };

    function becomeReady(load) {
        // The widget fires READY again on every load(), and load()'s callback fires too.
        if (load !== loads || readyFor === load) {
            return;
        }
        readyFor = load;
        ready = true;
        applyVolume();
        call('onReady');
    }

    function create(trackId) {
        const SC = getSC();
        if (!SC || typeof SC.Widget !== 'function') {
            call('onError', PLAYER_UNAVAILABLE);
            return false;
        }

        const doc = container.ownerDocument || globalThis.document;
        iframe = doc.createElement('iframe');
        iframe.setAttribute('allow', 'autoplay; encrypted-media');
        iframe.setAttribute('frameborder', 'no');
        iframe.setAttribute('scrolling', 'no');
        iframe.setAttribute('title', 'SoundCloud player');
        iframe.setAttribute('width', '100%');
        iframe.setAttribute('height', '100%');
        iframe.src = widgetUrl(trackId);
        container.appendChild(iframe);

        widget = SC.Widget(iframe);
        const events = SC.Widget.Events;
        widget.bind(events.READY, () => becomeReady(loads));
        widget.bind(events.PLAY, () => {
            if (ready) {
                paused = false;
            }
        });
        widget.bind(events.PAUSE, () => {
            if (ready) {
                paused = true;
            }
        });
        widget.bind(events.PLAY_PROGRESS, (e) => {
            // Until the new track is ready, progress can still come from the previous one.
            if (!ready || !e || typeof e.currentPosition !== 'number') {
                return;
            }
            position = e.currentPosition / 1000;
            paused = false;
            if (pendingSeek !== null) {
                // The widget ignores seekTo() until the sound is playing; try once more now.
                const target = pendingSeek;
                pendingSeek = null;
                if (Math.abs(position - target) > 2) {
                    widget.seekTo(target * 1000);
                    position = target;
                }
            }
            call('onTimeUpdate');
        });
        widget.bind(events.FINISH, () => {
            if (ready) {
                paused = true;
                call('onEnded');
            }
        });
        widget.bind(events.ERROR, () => call('onError', null));
        return true;
    }

    return {
        get widget() {
            return widget;
        },

        load(trackId) {
            loads++;
            ready = false;
            position = 0;
            paused = true;
            pendingSeek = null;
            if (!widget) {
                create(trackId);
                return;
            }
            const load = loads;
            widget.load(trackApiUrl(trackId), Object.assign({}, WIDGET_OPTIONS, { callback: () => becomeReady(load) }));
        },

        play() {
            if (widget && ready) {
                widget.play();
            }
            return undefined;
        },

        pause() {
            if (widget) {
                widget.pause();
            }
            paused = true;
        },

        seek(seconds) {
            if (!widget || !ready) {
                return;
            }
            pendingSeek = paused ? seconds : null;
            widget.seekTo(seconds * 1000);
            position = seconds;
        },

        currentTime() {
            return position;
        },

        isPaused() {
            return paused;
        },

        setVolume(value) {
            volume = value;
            applyVolume();
        },

        destroy() {
            if (iframe && iframe.parentNode) {
                iframe.parentNode.removeChild(iframe);
            }
            iframe = null;
            widget = null;
            ready = false;
        },
    };
}
