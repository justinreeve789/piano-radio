"""The twelve Spotify-compatible features.

Five are measurements and come straight from dsp.py: tempo, key, mode, loudness and
time_signature. The other seven (danceability, energy, valence, acousticness,
instrumentalness, liveness, speechiness) are Spotify's own model outputs, each a 0-1 score
with no public definition. They are produced in one of two ways:

  calibrated  A model fitted to tracks that have both Spotify's values and audio we can
              analyse (see calibrate.py). This puts new tracks on the same scale as the
              existing library, which matters because the mood slider is computed from them.
  estimated   Fixed formulas built from published descriptions of each feature. Used until
              a calibration exists. Right in direction, approximate in scale.

Each result says which one produced it, in `features_source`.
"""

from __future__ import annotations

import os

import numpy as np

PERCEPTUAL = ["danceability", "energy", "valence", "acousticness", "instrumentalness",
              "liveness", "speechiness"]

DEFAULT_CALIBRATION = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                                   "models", "calibration.joblib")

_calibration_cache: dict = {}


def calibration_path() -> str:
    return os.environ.get("PIANO_ANALYZER_CALIBRATION", DEFAULT_CALIBRATION)


def _sigmoid(x: float) -> float:
    return float(1.0 / (1.0 + np.exp(-x)))


def _clip(x: float, low: float = 0.0, high: float = 1.0) -> float:
    return float(min(high, max(low, x)))


def estimate(measurements: dict, vector: dict, classification: dict) -> dict:
    """Formula-based estimates of the seven perceptual features."""
    loudness = measurements["loudness"]
    brightness = (vector["centroid_mean"] - 1500.0) / 1500.0
    density = (vector["note_density"] - 2.5) / 2.5

    # Energy tracks loudness most of all, then brightness and how busy the playing is.
    energy = _sigmoid(0.24 * (loudness + 13.0) + 0.8 * brightness + 0.5 * density)

    # Danceability: a clear, steady pulse at a moderate tempo.
    tempo_fit = float(np.exp(-((measurements["tempo"] - 118.0) / 45.0) ** 2))
    danceability = _clip(0.14 + 0.55 * measurements["tempo_confidence"] + 0.20 * tempo_fit
                         + 0.03 * min(measurements["beat_strength"], 5.0))

    # Valence: major, faster and brighter read as more positive; the tagger's mood classes help.
    hints = classification["hints"]
    valence = _sigmoid(-1.3 + 0.8 * measurements["mode"]
                       + 0.010 * (measurements["tempo"] - 100.0)
                       + 0.9 * brightness + 1.5 * (energy - 0.3)
                       + 6.0 * (hints["happy"] - hints["sad"]) - 2.0 * hints["tender"])

    acousticness = _clip(0.995 - 1.4 * classification["electronic"], 0.0, 0.995)
    instrumentalness = _clip(0.95 - 2.5 * classification["vocals"] - 1.0 * classification["speech"], 0.0, 0.95)
    liveness = _clip(0.09 + 0.9 * classification["audience"])
    speechiness = _clip(0.035 + 0.9 * classification["speech"], 0.0, 0.96)

    values = {
        "danceability": danceability, "energy": energy, "valence": valence,
        "acousticness": acousticness, "instrumentalness": instrumentalness,
        "liveness": liveness, "speechiness": speechiness,
    }
    return {k: round(v, 4) for k, v in values.items()}


def model_vector(vector: dict, tag_means: np.ndarray) -> np.ndarray:
    """The model input: the signal-processing vector followed by the tagger's mean class
    probabilities (as logits, so the model can work with them linearly)."""
    dsp = np.array([vector[k] for k in sorted(vector)], dtype=np.float64)
    p = np.clip(tag_means.astype(np.float64), 1e-5, 1 - 1e-5)
    return np.concatenate([dsp, np.log(p / (1 - p))])


def load_calibration(path: str | None = None):
    path = path or calibration_path()
    if not os.path.isfile(path):
        return None
    mtime = os.path.getmtime(path)
    cached = _calibration_cache.get(path)
    if cached is None or cached[0] != mtime:
        import joblib
        _calibration_cache[path] = (mtime, joblib.load(path))
    return _calibration_cache[path][1]


def apply_calibration(calibration: dict, x: np.ndarray) -> dict:
    """Predict the calibrated features for one model vector."""
    if len(x) != calibration["vector_length"]:
        raise ValueError("Calibration was fitted with a different analyzer version; run calibrate again.")
    out = {}
    for name, model in calibration["models"].items():
        low, high = calibration["ranges"].get(name, (0.0, 1.0))
        out[name] = round(_clip(float(model.predict(x.reshape(1, -1))[0]), low, high), 4)
    return out


def build(measurements: dict, vector: dict, classification: dict, tag_means: np.ndarray,
          calibration: dict | None = None) -> dict:
    """Assemble the Spotify-compatible feature set.

    Returns {"features": {12 values}, "features_source": "calibrated" | "estimated",
             "estimated": {7 formula values}} - the formula values are always included so the
    two can be compared.
    """
    estimated = estimate(measurements, vector, classification)
    features = dict(estimated)
    source = "estimated"

    if calibration is not None:
        features.update(apply_calibration(calibration, model_vector(vector, tag_means)))
        source = "calibrated"

    features.update({
        "tempo": round(measurements["tempo"], 2),
        "key": measurements["key"],
        "mode": measurements["mode"],
        "time_signature": measurements["time_signature"],
        "loudness": measurements["loudness"],
    })
    return {"features": features, "features_source": source, "estimated": estimated}
