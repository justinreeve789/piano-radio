import os
import sys

import numpy as np
import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

SR = 22050


def note(frequency: float, seconds: float, level: float = 0.3) -> np.ndarray:
    """A plucked, piano-like tone: a few harmonics with a fast attack and a decay."""
    t = np.arange(int(seconds * SR)) / SR
    tone = sum(np.sin(2 * np.pi * frequency * h * t) / h for h in (1, 2, 3, 4))
    envelope = np.minimum(t / 0.005, 1.0) * np.exp(-3.0 * t)
    return (level * tone * envelope).astype(np.float32)


def midi_hz(midi: int) -> float:
    return 440.0 * 2 ** ((midi - 69) / 12)


def render(bpm: float, beats_per_bar: int, bars: int, tonic: int = 60, minor: bool = False) -> np.ndarray:
    """A bar-by-bar chord pattern in a key: accented bass on beat one, chords on the rest."""
    scale = [0, 2, 3, 5, 7, 8, 10] if minor else [0, 2, 4, 5, 7, 9, 11]
    beat = 60.0 / bpm
    out = np.zeros(int((bars * beats_per_bar + 2) * beat * SR), dtype=np.float32)

    def add(midi: int, at: float, seconds: float, level: float) -> None:
        start = int(at * SR)
        tone = note(midi_hz(midi), seconds, level)
        out[start:start + len(tone)] += tone[:len(out) - start]

    def degree(d: int, octave_shift: int = 0) -> int:
        return tonic + 12 * octave_shift + scale[d % 7] + 12 * (d // 7)

    for bar in range(bars):
        root = [0, 5, 3, 4][bar % 4]
        start = bar * beats_per_bar * beat
        add(degree(root, -1), start, beat * beats_per_bar, 0.5)
        for b in range(beats_per_bar):
            for d in (root, root + 2, root + 4):
                add(degree(d), start + b * beat, beat, 0.25 if b == 0 else 0.12)
    return out / max(1.0, np.abs(out).max())


@pytest.fixture
def labels():
    from piano_analyzer.classify import GROUPS, HINTS
    names = []
    for group in list(GROUPS.values()) + list(HINTS.values()):
        for name in group:
            if name not in names:
                names.append(name)
    return names


@pytest.fixture
def make_tags(labels):
    """Build tagger output from {class name: per-window values or a constant}."""
    def build(windows: int, **classes):
        probabilities = np.full((windows, len(labels)), 0.001, dtype=np.float32)
        for name, values in classes.items():
            probabilities[:, labels.index(name.replace("_", " "))] = values
        times = [(i * 10.24, (i + 1) * 10.24) for i in range(windows)]
        return {"labels": labels, "probabilities": probabilities, "window_times": times}
    return build
