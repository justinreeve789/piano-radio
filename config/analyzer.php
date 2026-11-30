<?php

/*
 * Audio analysis and the crawlers that depend on it.
 *
 * The analyzer itself is the Python package in /analyzer. Everything here can be changed
 * without touching code; the thresholds in particular are meant to be tuned against your
 * own library (see analyzer/README.md).
 */

return [

    // Python interpreter with the analyzer's requirements installed.
    'python' => env('ANALYZER_PYTHON', base_path('analyzer/venv/bin/python')),

    // Directory containing the piano_analyzer package.
    'path' => base_path('analyzer'),

    // Cached analyses, keyed by video. Holds numbers only, never audio.
    'cache_dir' => env('ANALYZER_CACHE', storage_path('app/analyzer-cache')),

    // yt-dlp, used to fetch audio for analysis and to read channel and search listings.
    'ytdlp' => env('YTDLP_BIN', env('YOUTUBE_DL_BIN', 'yt-dlp')),

    // Cookies file for yt-dlp, if YouTube asks the server to sign in.
    'cookies' => env('YTDLP_COOKIES'),

    // Seconds allowed per track (download + analysis) before the run is abandoned.
    'timeout_per_track' => (int) env('ANALYZER_TIMEOUT', 300),

    // Tag at most this many ten-second windows per track. Null listens to the whole track,
    // which is what you want for catching a short vocal passage.
    'max_windows' => env('ANALYZER_MAX_WINDOWS'),

    /*
     * Accept / review / reject thresholds, passed to the analyzer. Scores are 0-1.
     * Instrumental music scores under 0.05 for vocals; clearly sung music 0.2 and up.
     */
    'thresholds' => [
        'vocals_review' => (float) env('ANALYZER_VOCALS_REVIEW', 0.08),
        'vocals_reject' => (float) env('ANALYZER_VOCALS_REJECT', 0.15),
        'speech_review' => (float) env('ANALYZER_SPEECH_REVIEW', 0.10),
        'speech_reject' => (float) env('ANALYZER_SPEECH_REJECT', 0.30),
        'piano_reject' => (float) env('ANALYZER_PIANO_REJECT', 0.08),
        'piano_accept' => (float) env('ANALYZER_PIANO_ACCEPT', 0.20),
        'solo_max_other' => (float) env('ANALYZER_SOLO_MAX_OTHER', 0.20),
    ],

    'spotify' => [
        // Ask Spotify for audio features before analysing locally. Spotify closed that
        // endpoint to most apps in November 2024; when it answers 403 we stop asking for
        // `retry_after_days` and analyse locally instead.
        'audio_features' => (bool) env('SPOTIFY_AUDIO_FEATURES', true),
        'retry_after_days' => 30,
        // How far a Spotify track's length may differ from the video's and still match.
        'duration_tolerance_ms' => 3000,
    ],

    'gate' => [
        // Tracks analysed to decide whether a new album or channel is piano music at all.
        'sample_size' => 4,
        // Share of the sample that must pass for the album to be imported.
        'min_accept_ratio' => 0.5,
        // A new channel is held to a higher standard than a new album by a known artist.
        'min_accept_ratio_new_artist' => 0.75,
        // Publish accepted tracks straight away. False imports everything unpublished.
        'auto_publish' => (bool) env('ANALYZER_AUTO_PUBLISH', true),
        // Publish borderline ("review") tracks too. Leave off to keep the no-vocals promise.
        'publish_review' => (bool) env('ANALYZER_PUBLISH_REVIEW', false),
    ],

    'discovery' => [
        // Searches used to find new artists on YouTube.
        'queries' => [
            'solo piano original composition',
            'original piano piece composer',
            'new solo piano album',
            'neoclassical piano original',
            'new age piano solo original',
            'piano instrumental original song',
            'contemporary piano composer',
            'felt piano original',
        ],
        'results_per_query' => 25,
        // Candidates analysed per run. Each one costs `sample_size` downloads.
        'candidates_per_run' => 5,
        // Videos outside this range aren't single tracks (shorts, mixes, live streams).
        'min_seconds' => 75,
        'max_seconds' => 900,
        // A channel needs this many track-length videos to be worth adding.
        'min_videos' => 5,
        // Most recent uploads considered per channel, and imported for a new artist.
        'channel_scan' => 60,
        'max_tracks_per_new_artist' => 40,
        // Titles that mean "not a track": lessons, compilations, karaoke and so on.
        'title_blocklist' => [
            'tutorial', 'lesson', 'how to play', 'synthesia', 'sheet music', 'karaoke', 'lyrics',
            'lyric video', 'reaction', 'review', 'unboxing', 'vlog', 'podcast', 'interview',
            'live stream', 'livestream', '24/7', 'hours of', 'hour of', '1 hour', '2 hours',
            '3 hours', '10 hours', 'playlist', 'compilation', 'mix)', 'full album', 'best of',
            'top 10', 'top 20', 'medley', 'mashup', 'feat.', 'ft.', 'vocal', 'sung by', 'singing',
            'choir', 'duet with', 'behind the scenes', 'trailer', 'teaser', '#shorts',
        ],
    ],

    'soundcloud' => [
        // A SoundCloud upload is the same recording as a track already in the catalogue (by
        // the same artist, with the same title) if their lengths differ by no more than this.
        // It is then added as that track's SoundCloud source instead of as a new track.
        'match_tolerance_ms' => 4000,
        // Most recent uploads imported by music:addsoundcloud for an artist.
        'import_limit' => 200,
    ],

    'update' => [
        // Artists checked per run, least recently checked first.
        'artists_per_run' => 25,
        // Most recent uploads looked at for a YouTube or SoundCloud artist.
        'channel_scan' => 30,
    ],

    /*
     * Title keywords that add a tag to an imported track. Matched as whole words,
     * case-insensitively, against the track and album titles.
     */
    'tag_keywords' => [
        'christmas' => [
            'christmas', 'xmas', 'noel', 'noël', 'carol', 'silent night', 'jingle bells',
            'o holy night', 'away in a manger', 'first noel', 'deck the halls', 'winter wonderland',
            'let it snow', 'santa', 'advent', 'nutcracker', 'auld lang syne', 'o come all ye faithful',
            'joy to the world', 'hark the herald', 'what child is this', 'greensleeves',
        ],
        'sacred' => [
            'hymn', 'hymns', 'worship', 'gospel', 'amazing grace', 'ave maria', 'psalm', 'prayer',
            'how great thou art', 'be thou my vision', 'it is well', 'abide with me', 'nearer my god',
            'come thou fount', 'holy holy holy', 'great is thy faithfulness', 'blessed assurance',
        ],
        'classical' => [
            'bach', 'beethoven', 'chopin', 'mozart', 'debussy', 'liszt', 'schubert', 'schumann',
            'rachmaninoff', 'rachmaninov', 'satie', 'ravel', 'brahms', 'tchaikovsky', 'mendelssohn',
            'haydn', 'scarlatti', 'grieg', 'scriabin', 'prokofiev', 'handel', 'nocturne op', 'sonata no',
            'prelude in', 'etude op', 'étude', 'opus', 'bwv', 'k. ', 'gymnopédie', 'gymnopedie',
            'clair de lune', 'für elise', 'fur elise', 'moonlight sonata',
        ],
    ],
];
