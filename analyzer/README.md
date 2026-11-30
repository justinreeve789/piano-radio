# Audio analyzer

Listens to a track and reports:

- the twelve **Spotify-compatible audio features** stored in `track_data` (danceability,
  energy, key, loudness, mode, speechiness, acousticness, instrumentalness, liveness,
  valence, tempo, time_signature);
- whether it is **piano music**, whether it has **vocals or speech**, and whether it is
  **solo piano or piano with other instruments**, with a verdict: `accept`, `review` or `reject`;
- measurements Spotify never exposed: confidence for tempo, key and metre, dynamic range,
  note density, brightness, tuning, and where in the track any vocals were heard.

It exists because Spotify closed its audio-features and audio-analysis endpoints to new
apps on 27 November 2024, and because the site needs to add tracks Spotify doesn't have.
Spotify is still asked first (see below); this is what answers when Spotify doesn't.

It listens to YouTube videos and SoundCloud uploads alike (both are fetched with yt-dlp).

## Setup

Python 3.10+, `ffmpeg`, and `yt-dlp` (the real one: the old `youtube-dl` doesn't support
the options used). yt-dlp also recommends having `deno` installed for YouTube.

```
cd analyzer
python3 -m venv venv
venv/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu   # CPU build
venv/bin/pip install -r requirements.txt
cd .. && php artisan migrate && php artisan music:analyze --doctor
```

The first run downloads the tagging model (about 350 MB) from Hugging Face. Settings are in
`config/analyzer.php`; the ones you may need in `.env`:

| Variable | Meaning |
|---|---|
| `ANALYZER_PYTHON` | Python to use. Default `analyzer/venv/bin/python`. |
| `YTDLP_BIN` | yt-dlp binary. Falls back to `YOUTUBE_DL_BIN`, then `yt-dlp` on the path. |
| `YTDLP_COOKIES` | Cookies file for yt-dlp, if YouTube asks the server to sign in. |
| `ANALYZER_AUTO_PUBLISH` | `false` imports everything unpublished, for you to release by hand. |
| `ANALYZER_PUBLISH_REVIEW` | `true` also publishes borderline tracks. Off by default. |
| `SOUNDCLOUD_CLIENT_ID` | Optional. Without it the id soundcloud.com's own pages use is read and cached (see SoundCloud below). |
| `SOUNDCLOUD_PLAYBACK` | `false` leaves tracks whose only source is SoundCloud out of the playlists. On by default. |
| `PIANO_ANALYZER_QUANTIZE` | `1` runs the model with 8-bit weights: nearly twice as fast, scores move by a few hundredths. |

## Commands

| Command | What it does |
|---|---|
| `music:analyze` | Audio features for tracks that lack them: Spotify first, local analysis otherwise. Also listens to tracks the crawlers imported and publishes or holds them. |
| `music:analyze --audit --limit=200` | Listens to tracks already in your library and changes nothing. Use it to see how often the gate would wrongly hold a known-good track. |
| `music:updateartists` | Checks existing artists for new albums (Spotify) and new uploads, albums or playlists (YouTube, SoundCloud); adds the ones that pass. |
| `music:addsoundcloud URL` | Imports a SoundCloud artist, album or track (see SoundCloud below). |
| `music:getsoundcloud` | Looks for SoundCloud uploads of tracks already in the catalogue; `--missing` only for tracks with no YouTube video. |
| `music:discover` | Searches YouTube for new piano artists, listens to a sample of each channel, adds the ones that pass. |
| `music:review` | Lists crawled tracks held for review; `--approve=ID` / `--reject=ID`. |
| `music:discover --status` | Lists channels held for review; `--approve=ID` adds one. |
| `music:calibrate` | Fits the analyzer to Spotify's scale using your existing library (see below). |

`music:updateartists`, `music:discover` and `music:analyze` are scheduled nightly in
`app/Console/Kernel.php`. Each run is capped, so a first pass over a large catalogue takes
several nights. All three accept `--dry-run` or `--limit`.

The analyzer can also be run on its own:

```
venv/bin/python -m piano_analyzer analyze "https://www.youtube.com/watch?v=..." --pretty
venv/bin/python -m piano_analyzer analyze "https://api.soundcloud.com/tracks/788059708" --pretty
venv/bin/python -m piano_analyzer analyze some-file.mp3 --pretty
```

## How a track gets its features

1. **Spotify first.** If the track has a Spotify id (or, for a YouTube-only track, a
   Spotify track with the same artist, title and length), Spotify is asked for its audio
   features. For most apps this now answers 403; that is remembered for 30 days so the app
   stops asking. If your app still has access, Spotify's numbers are used and never overwritten.
2. **Otherwise the audio is analysed.** `track_data.source` records which (`spotify` or `local`).

Audio is fetched with yt-dlp into a temporary directory, decoded, and deleted before the
analysis starts. Only numbers are kept (in `storage/app/analyzer-cache`), so nothing is
downloaded twice and changed thresholds apply without re-downloading.

## SoundCloud

SoundCloud is a second place tracks come from, next to Spotify and YouTube. Its tracks
are listened to, gated and tagged exactly like YouTube videos, get the same twelve
features, and play in the same playlists (through SoundCloud's embedded player).

```
php artisan music:addsoundcloud https://soundcloud.com/some-pianist            # an artist
php artisan music:addsoundcloud https://soundcloud.com/some-pianist/sets/album # one album or playlist
php artisan music:addsoundcloud https://soundcloud.com/some-pianist/a-track    # one track
```

- **An artist** link imports their albums and playlists (each judged on a sample first,
  like a new YouTube playlist), then their other uploads into an album named after them.
  The artist is followed: `music:updateartists` picks up what they upload later.
- **An album or track** link imports just that, and doesn't follow the artist.
- Only the uploader's own tracks are taken. A playlist can hold other people's tracks;
  those are left out (the command says how many), and their uploaders can be imported separately.
- **Previews are skipped.** Labels often put only a 30-second preview on SoundCloud
  (`policy: SNIP`); so do tracks blocked in the server's country, private tracks and tracks
  whose owner turned off embedding. The command reports how many it skipped and why. As a
  second guard, an analysis of a SoundCloud track that heard far less audio than the track
  is long counts as a failed download, not a verdict.
- **No duplicates.** An upload of a recording the catalogue already has (same ISRC, or the
  same artist, title and length within four seconds) becomes another source of that track
  instead of a new one.
- **Existing artists.** An artist is matched by SoundCloud id, then by a SoundCloud link
  already on their page, and otherwise you're asked when one has the same name.
  `--artist=ID` names the artist yourself.
- **Options.** `--later` imports without listening (the nightly `music:analyze` does it);
  `--trust` publishes every playable track and keeps the analysis as information only;
  `--tag=solo` tags the artist; `--dry-run` shows what would happen.

A track with both a YouTube video and a SoundCloud upload is played (and analysed) from
YouTube; SoundCloud is used when there is no video. When a listener's player can't play a
SoundCloud upload it is reported like a broken video, and `track:clean` removes the source.

SoundCloud's data comes from api-v2.soundcloud.com, the API soundcloud.com itself uses,
with the client id its pages use (read and cached for a week, and read again when
SoundCloud rotates it), the same way yt-dlp does it. Set `SOUNDCLOUD_CLIENT_ID` to use a
fixed one instead. This is not SoundCloud's documented public API, so if SoundCloud
changes it, `SoundCloudClient` is the one class to update.

## How the gate works

A pretrained sound-tagging model (Audio Spectrogram Transformer, trained on AudioSet's 527
classes) hears the track in back-to-back ten-second windows. From its per-window
probabilities:

- **vocals**: the chance that any of fourteen voice classes (singing, choir, opera,
  humming, rapping...) is present, summarised as the mean of the strongest tenth of the
  windows. One sung chorus scores as high as a fully sung track.
- **piano**: mean piano probability across the track.
- **other instruments**: share of windows where strings, guitar, drums and so on are
  clearly present. Above 20%, the track is tagged `instrumental` rather than `solo`.

| Score | Accept | Review | Reject |
|---|---|---|---|
| vocals | below 0.08 | 0.08 - 0.15, or one window above 0.15 | 0.15 and up |
| speech | below 0.10 | 0.10 - 0.30 | 0.30 and up |
| piano | 0.20 and up | 0.08 - 0.20 | below 0.08 |

A new album is judged on a sample of four tracks before anything is imported (half must
pass; three quarters for a brand-new artist). A rejected album is saved unpublished so it
isn't checked again. In an accepted album every track is still judged on its own, so one
song on an instrumental album stays out. Only tracks a crawler added are published or held
by the verdict; analysing a track you added yourself never unpublishes it.

Tags: `solo` / `instrumental` come from the audio; `christmas`, `sacred` and `classical`
from title keywords (`tag_keywords` in the config).

## Matching Spotify's scale: calibration

Tempo, key, mode, loudness and time signature are measured. The other seven features are
Spotify's own model outputs with no public definition, so out of the box they are
**estimates** from fixed formulas: sensible in direction, approximate in scale.

Your library already has Spotify's values for thousands of tracks. `php artisan
music:calibrate` analyses a sample of them and fits a model per feature so new tracks land
on the same scale as the old ones, which matters because the mood slider is computed from
these numbers. It prints the error on held-out tracks next to the error you'd get by
guessing the library average, so you can see which features it reproduces well. Each
result records which method produced it (`features_source`: `calibrated` or `estimated`).

Run it once after setup (about half a minute per track the first time; interrupted runs
resume), then `music:analyze --force --local-only` to redo any tracks analysed before it.

## What has been measured, and what hasn't

Checked while building this, on public-domain recordings and synthesised piano with known answers:

- **Tempo**: exact on 8 of 8 synthesised pieces (60-150 BPM). On real rubato playing the
  reported confidence is low (0.12-0.16), which is the honest answer.
- **Key**: 8 of 8 synthesised; 3 of 4 Chopin recordings (the "Raindrop" prelude came out
  as A-flat instead of D-flat, with low confidence).
- **Time signature**: 8 of 8 synthesised plus a real waltz. Compound metres come out as 3 or 4.
- **Gate**: of 25 recordings and mixes, every one containing a voice (choir, tenor, pop
  vocal, speech, and piano with vocals mixed in as quietly as -24 dB) was rejected or held;
  none was accepted. All four solo-piano recordings and all eight synthesised (sampled)
  piano pieces were accepted as solo. A 1930s piano trio recording was held for review
  (piano not clearly present).

Not measured: how closely the estimated perceptual features match Spotify's (there was no
Spotify data to compare against; `music:calibrate` reports this on your library), and the
false-reject rate on your catalogue (`music:analyze --audit` reports that). The gate's
test set is small, so treat the thresholds as a starting point.

Known weak spots: synthesised "choir" pads are not heard as vocals; in an ensemble where
the piano is in the background, the piano score can fall into the review band; a spoken
intro shorter than a window may only reach "review".

## Speed

About 30 seconds per four-minute track on two CPU cores, nearly all of it the tagging
model. `PIANO_ANALYZER_QUANTIZE=1` brings that to about 20 seconds. A GPU is not required.

## Tests

```
venv/bin/pip install pytest && venv/bin/python -m pytest tests     # analyzer (no model or network needed)
vendor/bin/phpunit                                                  # Laravel side, with fake Spotify, YouTube and analyzer
```
