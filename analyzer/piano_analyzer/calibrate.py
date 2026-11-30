"""Fit the perceptual features to Spotify's scale.

Input: tracks that already have Spotify's audio features and a playable source. Each one is
analysed, and a regularised linear model per feature learns the mapping from what the
analyzer hears to the number Spotify gave. Accuracy is measured on tracks held out from
the fit and printed, so you can see how close the replica is before trusting it.
"""

from __future__ import annotations

import json
import sys

import numpy as np

from . import __version__, features, pipeline, tagger

MIN_TRACKS = 60


def gather(rows: list[dict], log=sys.stderr, **listen_options) -> tuple[np.ndarray, list[dict], int]:
    """Analyse every row; returns (model vectors, the rows that worked, number that failed)."""
    vectors, kept, failed = [], [], 0
    for i, row in enumerate(rows, 1):
        try:
            heard = pipeline.listen(row["source"], **listen_options)
        except Exception as exc:  # one bad download shouldn't stop a long run
            failed += 1
            print(f"[{i}/{len(rows)}] skipped {row['source']}: {exc}", file=log)
            continue
        vectors.append(features.model_vector(heard["vector"], heard["probabilities"].mean(axis=0)))
        kept.append(row)
        if i % 25 == 0:
            print(f"[{i}/{len(rows)}] analysed", file=log)
    return np.array(vectors), kept, failed


def fit(x: np.ndarray, rows: list[dict]) -> dict:
    """Fit one model per feature and measure it with 5-fold cross-validation."""
    from sklearn.linear_model import RidgeCV
    from sklearn.model_selection import KFold, cross_val_predict
    from sklearn.pipeline import make_pipeline
    from sklearn.preprocessing import StandardScaler

    models, report, ranges = {}, {}, {}
    folds = KFold(n_splits=5, shuffle=True, random_state=0)
    for name in features.PERCEPTUAL:
        index = [i for i, row in enumerate(rows) if row["targets"].get(name) is not None]
        if len(index) < MIN_TRACKS:
            continue
        xs = x[index]
        ys = np.array([float(rows[i]["targets"][name]) for i in index])

        def make():
            return make_pipeline(StandardScaler(), RidgeCV(alphas=np.logspace(0, 4, 13)))

        held_out = cross_val_predict(make(), xs, ys, cv=folds)
        spread = ys.std()
        report[name] = {
            "tracks": len(index),
            "mean_abs_error": round(float(np.abs(held_out - ys).mean()), 4),
            # Error if you simply guessed the library's average every time. The model is
            # only useful for a feature where it beats this clearly.
            "baseline_abs_error": round(float(np.abs(ys - ys.mean()).mean()), 4),
            "correlation": round(float(np.corrcoef(held_out, ys)[0, 1]), 4) if spread > 0 else None,
        }
        models[name] = make().fit(xs, ys)
        ranges[name] = (0.0, 1.0)

    return {
        "analyzer_version": __version__,
        "model": tagger.model_id(),
        "vector_length": int(x.shape[1]),
        "models": models,
        "ranges": ranges,
        "report": report,
    }


def run(input_path: str, output_path: str, **listen_options) -> dict:
    import joblib

    with open(input_path) as handle:
        rows = [json.loads(line) for line in handle if line.strip()]
    x, kept, failed = gather(rows, **listen_options)
    if len(kept) < MIN_TRACKS:
        raise SystemExit(f"Only {len(kept)} usable tracks; need at least {MIN_TRACKS} to calibrate.")

    calibration = fit(x, kept)
    joblib.dump(calibration, output_path)
    return {"output": output_path, "tracks_used": len(kept), "tracks_failed": failed,
            "report": calibration["report"]}
