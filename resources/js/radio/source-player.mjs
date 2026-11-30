/*
 * One player for RadioStation over several embedded ones: YouTube (youtube-player.mjs) and
 * SoundCloud (soundcloud-player.mjs).
 *
 * load(id, type) hands the track to the player for its source and pauses the other one;
 * every other call goes to whichever player is active. Events from an inactive player are
 * dropped, so a late "ended" from the previous YouTube video can't end a SoundCloud track.
 *
 * factories: { youtube: (handlers) => player, soundcloud: (handlers) => player }
 * handlers:  { onReady(), onTimeUpdate(), onEnded(), onError(code) }, as for one player
 * onSwitch:  (type) => void, called when the active player changes (to show it on the page)
 */

import { PLAYER_UNAVAILABLE } from './station.mjs';

export function createSourcePlayer(factories, handlers = {}, onSwitch = () => {}) {
    const players = {};
    let active = null;

    for (const [type, factory] of Object.entries(factories)) {
        const forward = (name) => (...args) => {
            if (active === type && typeof handlers[name] === 'function') {
                handlers[name](...args);
            }
        };
        players[type] = factory({
            onReady: forward('onReady'),
            onTimeUpdate: forward('onTimeUpdate'),
            onEnded: forward('onEnded'),
            onError: forward('onError'),
        });
    }

    const current = () => (active ? players[active] : null);

    return {
        get active() {
            return active;
        },

        player(type) {
            return players[type] || null;
        },

        load(id, type = 'youtube') {
            if (!players[type]) {
                if (current()) {
                    current().pause();
                }
                active = null;
                if (typeof handlers.onError === 'function') {
                    handlers.onError(PLAYER_UNAVAILABLE);
                }
                return;
            }
            if (active && active !== type) {
                players[active].pause();
            }
            if (active !== type) {
                active = type;
                onSwitch(type);
            }
            players[type].load(id);
        },

        play() {
            return current() ? current().play() : undefined;
        },

        pause() {
            if (current()) {
                current().pause();
            }
        },

        seek(position) {
            if (current()) {
                current().seek(position);
            }
        },

        currentTime() {
            return current() ? current().currentTime() : 0;
        },

        isPaused() {
            return current() ? current().isPaused() : true;
        },

        setVolume(volume) {
            if (current()) {
                current().setVolume(volume);
            }
        },

        destroy() {
            for (const player of Object.values(players)) {
                if (typeof player.destroy === 'function') {
                    player.destroy();
                }
            }
            active = null;
        },
    };
}
