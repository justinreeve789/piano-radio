"""Sound tagging with a pretrained AudioSet model.

The model (Audio Spectrogram Transformer, trained on AudioSet's 527 sound classes) listens
to the track in ten-second windows and says what it hears in each: piano, singing, speech,
strings, applause, rain, and so on. Everything in classify.py is built on those per-window
probabilities.

The model is loaded lazily and once per process, so analysing many tracks in one run only
pays the load time once.
"""

from __future__ import annotations

import os

import librosa
import numpy as np

DEFAULT_MODEL = "MIT/ast-finetuned-audioset-10-10-0.4593"
MODEL_SR = 16000
WINDOW_SECONDS = 10.24  # what the model was trained on
WINDOW = int(WINDOW_SECONDS * MODEL_SR)

_loaded: dict = {}


def model_id() -> str:
    """Model name, with a suffix when quantised (so cached results aren't mixed)."""
    name = os.environ.get("PIANO_ANALYZER_MODEL", DEFAULT_MODEL)
    return name + "#int8" if quantized() else name


def quantized() -> bool:
    """PIANO_ANALYZER_QUANTIZE=1 runs the model with 8-bit weights: a little under twice as
    fast on a CPU, with scores that move by a few hundredths."""
    return os.environ.get("PIANO_ANALYZER_QUANTIZE", "") not in ("", "0", "false")


def _load():
    key = model_id()
    name = key.removesuffix("#int8")
    if key not in _loaded:
        import torch
        from transformers import ASTFeatureExtractor, ASTForAudioClassification
        from transformers.utils import logging as transformers_logging

        transformers_logging.set_verbosity_error()
        import warnings
        with warnings.catch_warnings():
            warnings.simplefilter("ignore")
            extractor = ASTFeatureExtractor.from_pretrained(name)
            model = ASTForAudioClassification.from_pretrained(name).eval()
            if quantized():
                model = torch.quantization.quantize_dynamic(model, {torch.nn.Linear}, dtype=torch.qint8)
        threads = os.environ.get("PIANO_ANALYZER_THREADS")
        if threads:
            torch.set_num_threads(int(threads))
        labels = [model.config.id2label[i] for i in range(model.config.num_labels)]
        _loaded[key] = (extractor, model, labels)
    return _loaded[key]


def labels() -> list[str]:
    return _load()[2]


def window_starts(total: int, max_windows: int | None = None) -> list[int]:
    """Sample offsets of the windows covering `total` samples.

    Windows are back to back, so the whole track is heard. A leftover tail is covered by
    one extra window aligned to the end. With `max_windows`, an evenly spaced subset is used
    instead: faster, but a short vocal passage can fall between windows.
    """
    if total <= WINDOW:
        return [0]
    starts = list(range(0, total - WINDOW + 1, WINDOW))
    if total - (starts[-1] + WINDOW) > MODEL_SR:  # more than a second left over
        starts.append(total - WINDOW)
    if max_windows and len(starts) > max_windows:
        picks = np.linspace(0, len(starts) - 1, max_windows).round().astype(int)
        starts = [starts[i] for i in sorted(set(picks))]
    return starts


def tag(mono: np.ndarray, sr: int, max_windows: int | None = None, batch_size: int = 4) -> dict:
    """Per-window class probabilities for one track.

    Returns {"labels": [527 names], "probabilities": array (windows, 527),
             "window_times": [(start_s, end_s), ...]}.
    """
    import torch

    extractor, model, names = _load()
    audio = mono if sr == MODEL_SR else librosa.resample(mono, orig_sr=sr, target_sr=MODEL_SR)
    if len(audio) < WINDOW:
        audio = np.pad(audio, (0, WINDOW - len(audio)))

    starts = window_starts(len(audio), max_windows)
    out = []
    with torch.inference_mode():
        for i in range(0, len(starts), batch_size):
            batch = [audio[s:s + WINDOW] for s in starts[i:i + batch_size]]
            inputs = extractor(batch, sampling_rate=MODEL_SR, return_tensors="pt")
            out.append(torch.sigmoid(model(**inputs).logits).numpy())

    return {
        "labels": names,
        "probabilities": np.concatenate(out),
        "window_times": [(s / MODEL_SR, (s + WINDOW) / MODEL_SR) for s in starts],
    }
