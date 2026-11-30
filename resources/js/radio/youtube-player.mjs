/*
 * Connects Plyr's YouTube provider to RadioStation's player interface:
 *
 *   { load(videoId), play(), pause(), seek(position), currentTime(), isPaused(), setVolume(volume) }
 *
 * Plyr is only created when the first video is loaded, so the YouTube player is never built
 * with an empty or placeholder video id (which YouTube rejects with error 2).
 *
 * handlers: { onReady(), onTimeUpdate(), onEnded(), onError(code) }
 */

export const PLYR_OPTIONS = {
    // The radio has no visible controls; the station decides what plays and when.
    controls: [],
    clickToPlay: false,
    disableContextMenu: true,
    hideControls: true,
    keyboard: { focused: false, global: false },
    fullscreen: { enabled: false },
    tooltips: { controls: false, seek: false },
    // The station sets the volume for every track, so Plyr mustn't restore an older one.
    storage: { enabled: false },
    loadSprite: false,
    autoplay: false,
    youtube: {
        rel: 0,
        iv_load_policy: 3,
        modestbranding: 1,
    },
};

export function createYouTubePlayer(target, handlers = {}, PlyrClass, options = PLYR_OPTIONS) {
    let plyr = null;
    let volume = null;

    const call = (name, ...args) => {
        if (typeof handlers[name] === 'function') {
            handlers[name](...args);
        }
    };

    // YouTube's API methods only exist once its player is ready.
    const embed = (method, ...args) => {
        if (plyr && plyr.embed && typeof plyr.embed[method] === 'function') {
            try {
                return plyr.embed[method](...args);
            } catch (e) {
                // Not ready yet.
            }
        }
        return undefined;
    };

    function create(videoId) {
        target.setAttribute('data-plyr-provider', 'youtube');
        target.setAttribute('data-plyr-embed-id', videoId);
        plyr = new PlyrClass(target, options);

        // Plyr fires "ready" again every time the source changes.
        plyr.on('ready', () => {
            if (volume !== null) {
                plyr.volume = volume;
            }
            call('onReady');
        });
        plyr.on('canplay', () => call('onReady'));
        plyr.on('timeupdate', () => call('onTimeUpdate'));
        plyr.on('ended', () => call('onEnded'));
        plyr.on('error', () => {
            const error = plyr.media && plyr.media.error;
            call('onError', error ? error.code : null);
        });
    }

    return {
        get plyr() {
            return plyr;
        },

        load(videoId) {
            if (!plyr) {
                create(videoId);
                return;
            }
            plyr.source = {
                type: 'video',
                sources: [{ src: videoId, provider: 'youtube' }],
            };
        },

        play() {
            if (!plyr) {
                return undefined;
            }
            const result = plyr.play();
            // Seeking a YouTube video that hasn't played yet makes Plyr mute it (so it doesn't
            // start by itself), and Plyr only unmutes when it pauses again. The station seeks
            // before every new video starts, so unmute here or the radio plays silently.
            if (!plyr.muted && embed('isMuted') === true) {
                embed('unMute');
            }
            return result;
        },

        pause() {
            if (plyr) {
                plyr.pause();
            }
        },

        seek(position) {
            if (!plyr) {
                return;
            }
            try {
                plyr.currentTime = position;
            } catch (e) {
                // Not ready yet; the station seeks again once it is.
            }
        },

        currentTime() {
            return (plyr && plyr.currentTime) || 0;
        },

        isPaused() {
            return plyr ? plyr.paused : true;
        },

        setVolume(value) {
            volume = value;
            if (plyr) {
                plyr.volume = value;
            }
        },

        destroy() {
            if (plyr) {
                plyr.destroy();
                plyr = null;
            }
        },
    };
}
