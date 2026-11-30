"""One track in, one result out."""

from __future__ import annotations

import hashlib
import json
import os
import time

import numpy as np

from . import __version__, audio, classify, dsp, features, tagger

# Measurements copied into the result's "extended" block: what Spotify's API didn't give you.
EXTENDED = ["tempo_confidence", "tempo_stability", "time_signature_confidence", "key_name",
            "key_confidence", "dynamic_range_db", "peak_db", "tuning_cents", "note_density",
            "brightness_hz", "beat_strength"]


def _cache_file(cache_dir: str, source: str, max_windows: int | None) -> str:
    key = "|".join([audio.source_id(source), __version__, tagger.model_id(), str(max_windows or 0)])
    return os.path.join(cache_dir, hashlib.sha1(key.encode()).hexdigest() + ".npz")


def _listen(source: str, ytdlp: str, cookies: str | None, max_seconds: float,
            max_windows: int | None) -> dict:
    """The expensive part: fetch, decode, measure and tag. Its output is what gets cached."""
    sound = audio.load(source, ytdlp=ytdlp, cookies=cookies, max_seconds=max_seconds)
    measured = dsp.analyze(sound.stereo, sound.mono, sound.sr)
    tags = tagger.tag(sound.mono, sound.sr, max_windows=max_windows)
    return {
        "duration": sound.duration,
        "truncated": sound.truncated,
        "measurements": measured["measurements"],
        "vector": measured["vector"],
        "probabilities": tags["probabilities"],
        "window_times": tags["window_times"],
    }


def listen(source: str, cache_dir: str | None = None, ytdlp: str = "yt-dlp",
           cookies: str | None = None, max_seconds: float = audio.DEFAULT_MAX_SECONDS,
           max_windows: int | None = None) -> dict:
    """`_listen` with an on-disk cache keyed by source, analyzer version and model.

    The cache holds the measurements and the tagger's raw probabilities, not the verdict,
    so changed thresholds or a new calibration apply without downloading anything again.
    """
    path = _cache_file(cache_dir, source, max_windows) if cache_dir else None
    if path and os.path.isfile(path):
        with np.load(path, allow_pickle=False) as stored:
            heard = json.loads(str(stored["meta"]))
            heard["probabilities"] = stored["probabilities"].astype(np.float32)
            heard["window_times"] = [tuple(t) for t in stored["window_times"].tolist()]
            heard["cached"] = True
            return heard

    heard = _listen(source, ytdlp, cookies, max_seconds, max_windows)
    if path:
        os.makedirs(cache_dir, exist_ok=True)
        meta = {k: heard[k] for k in ("duration", "truncated", "measurements", "vector")}
        temporary = path + ".tmp.npz"
        np.savez_compressed(temporary, meta=json.dumps(meta),
                            probabilities=heard["probabilities"].astype(np.float16),
                            window_times=np.array(heard["window_times"]))
        os.replace(temporary, path)
    heard["cached"] = False
    return heard


def analyze(source: str, thresholds: dict | None = None, calibration: dict | None = None,
            **listen_options) -> dict:
    """Full analysis of one file or URL."""
    started = time.time()
    heard = listen(source, **listen_options)

    tags = {"labels": tagger.labels(), "probabilities": heard["probabilities"],
            "window_times": heard["window_times"]}
    classification = classify.classify(tags, thresholds)
    built = features.build(heard["measurements"], heard["vector"], classification,
                           heard["probabilities"].mean(axis=0), calibration)

    extended = {k: heard["measurements"][k] for k in EXTENDED}
    extended["estimated"] = built["estimated"]

    return {
        "source": source,
        "analyzer_version": __version__,
        "model": tagger.model_id(),
        "duration_ms": int(round(heard["duration"] * 1000)),
        "truncated": heard["truncated"],
        "features": built["features"],
        "features_source": built["features_source"],
        "extended": extended,
        "classification": classification,
        "cached": heard["cached"],
        "elapsed_seconds": round(time.time() - started, 2),
    }
