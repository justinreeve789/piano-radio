import json

import numpy as np
import pytest

from conftest import SR, render
from piano_analyzer import calibrate, classify, dsp, features, pipeline, tagger


@pytest.fixture
def heard(make_tags):
    mono = render(100, 4, 16)
    measured = dsp.analyze(np.stack([mono, mono], axis=1), mono, SR)
    tags = make_tags(4, Piano=0.5)
    return measured, tags, classify.classify(tags)


def test_estimates_are_in_range_and_piano_like(heard):
    measured, tags, classification = heard
    built = features.build(measured["measurements"], measured["vector"], classification,
                           tags["probabilities"].mean(axis=0))
    values = built["features"]
    assert built["features_source"] == "estimated"
    assert set(values) == {"danceability", "energy", "key", "loudness", "mode", "speechiness",
                           "acousticness", "instrumentalness", "liveness", "valence", "tempo",
                           "time_signature"}
    for name in features.PERCEPTUAL:
        assert 0.0 <= values[name] <= 1.0
    assert values["acousticness"] > 0.9
    assert values["instrumentalness"] > 0.9
    assert values["speechiness"] < 0.1


def test_vocals_lower_instrumentalness(heard, make_tags):
    measured, _, _ = heard
    sung = make_tags(4, Piano=0.4, Singing=0.3)
    built = features.build(measured["measurements"], measured["vector"], classify.classify(sung),
                           sung["probabilities"].mean(axis=0))
    assert built["features"]["instrumentalness"] < 0.5


def test_calibration_fit_recovers_a_known_relationship():
    rng = np.random.default_rng(0)
    x = rng.normal(size=(200, 30))
    energy = np.clip(0.3 + 0.1 * x[:, 0] - 0.05 * x[:, 1], 0, 1)
    rows = [{"targets": {"energy": float(e)}} for e in energy]
    fitted = calibrate.fit(x, rows)
    assert list(fitted["models"]) == ["energy"]  # features without targets are left alone
    report = fitted["report"]["energy"]
    assert report["correlation"] > 0.95
    assert report["mean_abs_error"] < report["baseline_abs_error"] / 3
    predicted = features.apply_calibration(fitted, x[0])
    assert predicted["energy"] == pytest.approx(energy[0], abs=0.03)


def test_calibrated_values_replace_estimates_but_measurements_stay(heard):
    measured, tags, classification = heard
    means = tags["probabilities"].mean(axis=0)

    class Constant:
        def predict(self, x):
            return np.array([1.7])  # out of range on purpose

    length = len(features.model_vector(measured["vector"], means))
    calibration = {"vector_length": length, "models": {"energy": Constant()}, "ranges": {}}
    built = features.build(measured["measurements"], measured["vector"], classification, means, calibration)
    assert built["features_source"] == "calibrated"
    assert built["features"]["energy"] == 1.0  # clipped
    assert built["estimated"]["energy"] != 1.0
    assert built["features"]["tempo"] == pytest.approx(100, rel=0.02)


def test_calibration_from_another_version_is_refused(heard):
    measured, tags, classification = heard
    with pytest.raises(ValueError):
        features.build(measured["measurements"], measured["vector"], classification,
                       tags["probabilities"].mean(axis=0),
                       {"vector_length": 3, "models": {"energy": None}, "ranges": {}})


def test_window_starts_cover_the_whole_track():
    total = int(tagger.WINDOW * 3.5)
    starts = tagger.window_starts(total)
    assert starts[0] == 0
    assert starts[-1] + tagger.WINDOW == total
    assert tagger.window_starts(tagger.WINDOW // 2) == [0]
    assert len(tagger.window_starts(tagger.WINDOW * 40, max_windows=8)) == 8


def test_listen_is_cached_and_thresholds_apply_without_listening_again(tmp_path, monkeypatch, make_tags, labels):
    mono = render(100, 4, 8)
    measured = dsp.analyze(np.stack([mono, mono], axis=1), mono, SR)
    tags = make_tags(6, Piano=0.5, Singing=0.1)
    calls = []

    def fake_listen(source, *args):
        calls.append(source)
        return {"duration": 20.0, "truncated": False, **measured,
                "probabilities": tags["probabilities"], "window_times": tags["window_times"]}

    monkeypatch.setattr(pipeline, "_listen", fake_listen)
    monkeypatch.setattr(tagger, "labels", lambda: labels)
    monkeypatch.setattr(tagger, "model_id", lambda: "test-model")
    source = tmp_path / "track.wav"
    source.write_bytes(b"not really audio")

    first = pipeline.analyze(str(source), cache_dir=str(tmp_path / "cache"))
    second = pipeline.analyze(str(source), cache_dir=str(tmp_path / "cache"),
                              thresholds={"vocals_review": 0.5, "vocals_reject": 0.9})
    assert calls == [str(source)]
    assert (first["cached"], second["cached"]) == (False, True)
    assert (first["classification"]["verdict"], second["classification"]["verdict"]) == ("review", "accept")
    assert second["features"] == first["features"]
    json.dumps(second)  # the result must be plain JSON


def test_calibrate_run_skips_failures_and_saves_a_usable_model(tmp_path, monkeypatch, heard, labels):
    measured, tags, classification = heard
    rng = np.random.default_rng(1)
    monkeypatch.setattr(tagger, "model_id", lambda: "test-model")

    def fake_listen(source, **options):
        if source.endswith("-gone"):
            raise RuntimeError("Download failed: video unavailable")
        seed = int(source.rsplit("-", 1)[1])
        vector = dict(measured["vector"])
        vector["loudness"] = -30.0 + seed * 0.2  # the one thing that varies between tracks
        return {"vector": vector, "probabilities": tags["probabilities"]}

    monkeypatch.setattr(pipeline, "listen", fake_listen)

    rows = [{"source": f"track-{i}", "targets": {"energy": 0.05 + i * 0.008 + rng.normal(0, 0.005)}} for i in range(80)]
    rows.append({"source": "track-gone", "targets": {"energy": 0.5}})
    input_path = tmp_path / "rows.jsonl"
    input_path.write_text("\n".join(json.dumps(row) for row in rows))
    output_path = tmp_path / "calibration.joblib"

    summary = calibrate.run(str(input_path), str(output_path))

    assert (summary["tracks_used"], summary["tracks_failed"]) == (80, 1)
    assert summary["report"]["energy"]["correlation"] > 0.95
    json.dumps(summary)

    calibration = features.load_calibration(str(output_path))
    quiet, loud = dict(measured["vector"], loudness=-29.0), dict(measured["vector"], loudness=-16.0)
    means = tags["probabilities"].mean(axis=0)
    energy = lambda vector: features.build(measured["measurements"], vector, classification, means, calibration)["features"]["energy"]
    assert energy(loud) > energy(quiet) + 0.3
