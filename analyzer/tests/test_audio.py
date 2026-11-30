"""Cache keys for the sources the crawlers hand the analyzer."""

from piano_analyzer import audio


def test_youtube_urls_share_a_key_per_video():
    assert audio.source_id("https://www.youtube.com/watch?v=dQw4w9WgXcQ") == "youtube:dQw4w9WgXcQ"
    assert audio.source_id("https://youtu.be/dQw4w9WgXcQ") == "youtube:dQw4w9WgXcQ"


def test_soundcloud_track_urls_are_keyed_by_track_id():
    assert audio.source_id("https://api.soundcloud.com/tracks/788059708") == "soundcloud:788059708"
    assert audio.source_id("https://api-v2.soundcloud.com/tracks/788059708") == "soundcloud:788059708"
    assert audio.source_id("https://api.soundcloud.com/tracks/soundcloud%3Atracks%3A788059708") == "soundcloud:788059708"


def test_other_urls_are_keyed_by_the_url():
    url = "https://soundcloud.com/terry-ken-846395759/etoile-original-piano-solo"
    assert audio.source_id(url) == f"url:{url}"
