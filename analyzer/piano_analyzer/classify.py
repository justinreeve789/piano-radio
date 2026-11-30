"""Is this piano music, does it have vocals, and is it solo piano?

Works from the tagger's per-window probabilities. Each question is answered by a group of
AudioSet classes, scored per window and then summarised over the track.
"""

from __future__ import annotations

import math

import numpy as np

# AudioSet class names, grouped by the question they answer. Names must match exactly:
# "Singing bowl" and "Speech synthesizer" exist too and are not what we mean.
GROUPS = {
    "vocals": [
        "Singing", "Male singing", "Female singing", "Child singing", "Synthetic singing",
        "Choir", "Chant", "Mantra", "Yodeling", "Humming", "Rapping", "Vocal music",
        "A capella", "Opera",
    ],
    "speech": [
        "Speech", "Male speech, man speaking", "Female speech, woman speaking",
        "Child speech, kid speaking", "Conversation", "Narration, monologue", "Whispering",
    ],
    # Digital pianos are sometimes heard as "Electric piano"; see PIANO_WEIGHTS.
    "piano": ["Piano", "Electric piano"],
    # Anything else carrying a part. These decide solo piano vs piano + instruments.
    "other_instruments": [
        "Guitar", "Electric guitar", "Bass guitar", "Acoustic guitar", "Steel guitar, slide guitar",
        "Banjo", "Sitar", "Mandolin", "Zither", "Ukulele", "Organ", "Electronic organ",
        "Hammond organ", "Synthesizer", "Sampler", "Percussion", "Drum kit",
        "Drum machine", "Drum", "Snare drum", "Bass drum", "Timpani", "Tabla", "Cymbal",
        "Tambourine", "Mallet percussion", "Marimba, xylophone", "Glockenspiel", "Vibraphone",
        "Steelpan", "Orchestra", "Brass instrument", "French horn", "Trumpet", "Trombone",
        "Bowed string instrument", "String section", "Violin, fiddle", "Pizzicato", "Cello",
        "Double bass", "Wind instrument, woodwind instrument", "Flute", "Saxophone", "Clarinet",
        "Harp", "Harmonica", "Accordion", "Didgeridoo", "Theremin",
    ],
    "electronic": [
        "Synthesizer", "Sampler", "Drum machine", "Electric guitar", "Electronic music",
        "House music", "Techno", "Drum and bass", "Electronica", "Electronic dance music",
        "Trance music",
    ],
    "audience": ["Applause", "Cheering", "Crowd", "Clapping"],
    # Nature sounds laid over the music ("piano with rain"), common on YouTube.
    "ambience": [
        "Rain", "Raindrop", "Rain on surface", "Thunderstorm", "Thunder", "Stream", "Waterfall",
        "Ocean", "Waves, surf", "Fire", "Crackle", "Bird", "Bird vocalization, bird call, bird song",
        "Wind",
    ],
    "music": ["Music"],
}

# Genre and mood classes reported as hints. They are weak evidence on their own; the
# Laravel side combines the genre ones with title keywords before tagging anything.
HINTS = {
    "christmas": ["Christmas music"],
    "classical": ["Classical music"],
    "sacred": ["Christian music", "Gospel music"],
    "happy": ["Happy music"],
    "sad": ["Sad music"],
    "tender": ["Tender music"],
    "exciting": ["Exciting music"],
}

# How much each piano class counts towards the piano score.
PIANO_WEIGHTS = {"Piano": 1.0, "Electric piano": 0.75}

# Groups where several classes describe the same thing ("Singing", "Choir", "Opera" for one
# voice). The model splits its confidence between them, so they are combined as
# "at least one of these is present" rather than by taking the strongest.
COMBINED = {"vocals", "speech"}

DEFAULT_THRESHOLDS = {
    # Vocals: at or above `vocals_reject` the track is rejected; between the two it is
    # held for review. The same pair applies to speech.
    # Instrumental music scores under 0.05 here; clearly sung music scores 0.2 and up.
    "vocals_review": 0.08,
    "vocals_reject": 0.15,
    "speech_review": 0.10,
    "speech_reject": 0.30,
    # Piano: below `piano_reject` it isn't piano music; between the two it is held for review.
    "piano_reject": 0.08,
    "piano_accept": 0.20,
    # Share of the track where another instrument is clearly present, above which the
    # track counts as piano + instruments rather than solo piano.
    "solo_max_other": 0.20,
    # A window counts as containing a group when its score reaches this.
    "window_presence": 0.25,
}


def _group_scores(probabilities: np.ndarray, labels: list[str], names: list[str],
                  combine: bool = False) -> np.ndarray:
    """Per-window score for a group of classes.

    By default the strongest class in the window. With `combine`, the probability that at
    least one of the classes is present (noisy-OR).
    """
    index = [labels.index(n) for n in names if n in labels]
    if not index:
        return np.zeros(len(probabilities))
    if combine:
        return 1.0 - np.prod(1.0 - probabilities[:, index], axis=1)
    return probabilities[:, index].max(axis=1)


def _piano_scores(probabilities: np.ndarray, labels: list[str]) -> np.ndarray:
    scores = np.zeros(len(probabilities))
    for name, weight in PIANO_WEIGHTS.items():
        if name in labels:
            scores = np.maximum(scores, weight * probabilities[:, labels.index(name)])
    return scores


def _sustained(scores: np.ndarray) -> float:
    """Track-level score that is sensitive to a short passage but not to a single blip.

    The mean of the strongest windows: the top 10% of them, and never fewer than two when
    the track has more than three windows. One sung chorus (two or three windows) scores
    as high as a fully sung track; one stray window is halved.
    """
    if len(scores) == 0:
        return 0.0
    count = max(2, math.ceil(0.10 * len(scores))) if len(scores) > 3 else 1
    return float(np.sort(scores)[-count:].mean())


def _segments(scores: np.ndarray, times: list[tuple[float, float]], threshold: float) -> list[dict]:
    """Merge consecutive windows at or above `threshold` into time ranges."""
    segments: list[dict] = []
    for score, (start, end) in zip(scores, times):
        if score < threshold:
            continue
        if segments and start <= segments[-1]["end"] + 0.5:
            segments[-1]["end"] = round(end, 2)
            segments[-1]["peak"] = round(max(segments[-1]["peak"], float(score)), 4)
        else:
            segments.append({"start": round(start, 2), "end": round(end, 2), "peak": round(float(score), 4)})
    return segments


def classify(tags: dict, thresholds: dict | None = None) -> dict:
    """Summarise the tagger output into scores, a style and a verdict.

    verdict: "accept"  piano music without vocals
             "review"  borderline; a person should listen
             "reject"  vocals, speech, or not piano
    style:   "solo" | "instrumental" (piano with other instruments) | "other" (not piano)
    """
    t = {**DEFAULT_THRESHOLDS, **(thresholds or {})}
    probabilities, labels, times = tags["probabilities"], tags["labels"], tags["window_times"]

    per_window = {name: _group_scores(probabilities, labels, classes, combine=name in COMBINED)
                  for name, classes in GROUPS.items()}
    per_window["piano"] = _piano_scores(probabilities, labels)

    vocals = _sustained(per_window["vocals"])
    speech = _sustained(per_window["speech"])
    vocals_peak = float(per_window["vocals"].max())
    speech_peak = float(per_window["speech"].max())
    piano = float(per_window["piano"].mean())
    other_share = float((per_window["other_instruments"] >= t["window_presence"]).mean())

    # Which other instruments, for the record: mean probability of each, strongest first.
    other_index = [labels.index(n) for n in GROUPS["other_instruments"] if n in labels]
    other_means = probabilities[:, other_index].mean(axis=0)
    instruments = {
        labels[other_index[i]]: round(float(other_means[i]), 4)
        for i in np.argsort(-other_means)[:5] if other_means[i] >= 0.05
    }

    reasons: list[str] = []
    verdict = "accept"

    def escalate(to: str, reason: str) -> None:
        nonlocal verdict
        reasons.append(reason)
        if to == "reject" or verdict == "accept":
            verdict = to

    if vocals >= t["vocals_reject"]:
        escalate("reject", f"vocals detected ({vocals:.2f})")
    elif vocals >= t["vocals_review"]:
        escalate("review", f"possible vocals ({vocals:.2f})")
    elif vocals_peak >= t["vocals_reject"]:
        # One window only: a single sung line, or a blip. Too short to call, too risky to pass.
        escalate("review", f"brief possible vocals (peak {vocals_peak:.2f})")

    if speech >= t["speech_reject"]:
        escalate("reject", f"speech detected ({speech:.2f})")
    elif speech >= t["speech_review"]:
        escalate("review", f"possible speech ({speech:.2f})")
    elif speech_peak >= t["speech_reject"]:
        escalate("review", f"brief possible speech (peak {speech_peak:.2f})")

    if piano < t["piano_reject"]:
        escalate("reject", f"not piano music (piano {piano:.2f})")
    elif piano < t["piano_accept"]:
        escalate("review", f"piano not clearly present ({piano:.2f})")

    if piano < t["piano_reject"]:
        style = "other"
    elif other_share > t["solo_max_other"]:
        style = "instrumental"
    else:
        style = "solo"

    hints = {name: round(float(_group_scores(probabilities, labels, classes).mean()), 4)
             for name, classes in HINTS.items()}

    return {
        "verdict": verdict,
        "reasons": reasons,
        "style": style,
        "piano": round(piano, 4),
        "vocals": round(vocals, 4),
        "vocals_peak": round(vocals_peak, 4),
        "speech": round(speech, 4),
        "speech_peak": round(speech_peak, 4),
        "other_instruments": round(other_share, 4),
        "instruments": instruments,
        "electronic": round(float(per_window["electronic"].mean()), 4),
        "audience": round(_sustained(per_window["audience"]), 4),
        "ambience": round(float(per_window["ambience"].mean()), 4),
        "music": round(float(per_window["music"].mean()), 4),
        "vocal_segments": _segments(per_window["vocals"], times, t["vocals_review"]),
        "hints": hints,
        "windows": len(probabilities),
    }
