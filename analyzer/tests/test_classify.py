import numpy as np

from piano_analyzer.classify import DEFAULT_THRESHOLDS, classify


def test_solo_piano_is_accepted(make_tags):
    result = classify(make_tags(24, Piano=0.5))
    assert result["verdict"] == "accept"
    assert result["style"] == "solo"
    assert result["reasons"] == []


def test_sung_track_is_rejected(make_tags):
    result = classify(make_tags(24, Piano=0.4, Singing=0.2, Female_singing=0.05))
    assert result["verdict"] == "reject"
    assert "vocals" in result["reasons"][0]


def test_one_sung_passage_is_enough_to_reject(make_tags):
    singing = np.full(24, 0.001)
    singing[10:13] = 0.3  # thirty seconds of vocals in a four-minute track
    result = classify(make_tags(24, Piano=0.5, Singing=singing))
    assert result["verdict"] == "reject"
    assert result["vocal_segments"] == [{"start": 102.4, "end": 133.12, "peak": result["vocals_peak"]}]


def test_single_stray_window_is_held_for_review_not_rejected(make_tags):
    singing = np.full(24, 0.001)
    singing[7] = 0.2
    result = classify(make_tags(24, Piano=0.5, Singing=singing))
    assert result["verdict"] == "review"


def test_split_confidence_across_vocal_classes_adds_up(make_tags):
    # No single class reaches the reject threshold, but together they do.
    result = classify(make_tags(24, Piano=0.5, Singing=0.07, Choir=0.06, Opera=0.06))
    assert result["vocals"] > DEFAULT_THRESHOLDS["vocals_reject"]
    assert result["verdict"] == "reject"


def test_speech_is_rejected(make_tags):
    result = classify(make_tags(12, Piano=0.5, Speech=0.6))
    assert result["verdict"] == "reject"
    assert "speech" in result["reasons"][0]


def test_piano_with_strings_is_instrumental(make_tags):
    result = classify(make_tags(24, Piano=0.35, **{"Violin,_fiddle": 0.5}))
    assert result["verdict"] == "accept"
    assert result["style"] == "instrumental"
    assert "Violin, fiddle" in result["instruments"]


def test_brief_other_instrument_stays_solo(make_tags):
    violin = np.full(24, 0.001)
    violin[:2] = 0.6  # under a fifth of the track
    assert classify(make_tags(24, Piano=0.5, **{"Violin,_fiddle": violin}))["style"] == "solo"


def test_no_piano_is_rejected(make_tags):
    result = classify(make_tags(24, Guitar=0.7))
    assert result["verdict"] == "reject"
    assert result["style"] == "other"


def test_faint_piano_is_held_for_review(make_tags):
    assert classify(make_tags(24, Piano=0.14))["verdict"] == "review"


def test_digital_piano_heard_as_electric_piano_counts(make_tags):
    result = classify(make_tags(24, Piano=0.1, Electric_piano=0.5))
    assert result["verdict"] == "accept"


def test_thresholds_can_be_overridden(make_tags):
    tags = make_tags(24, Piano=0.5, Singing=0.1)
    assert classify(tags)["verdict"] == "review"
    assert classify(tags, {"vocals_review": 0.2, "vocals_reject": 0.4})["verdict"] == "accept"
    assert classify(tags, {"vocals_reject": 0.05})["verdict"] == "reject"


def test_reject_is_not_downgraded_by_a_later_review_reason(make_tags):
    result = classify(make_tags(24, Piano=0.14, Singing=0.5))
    assert result["verdict"] == "reject"
    assert len(result["reasons"]) == 2
