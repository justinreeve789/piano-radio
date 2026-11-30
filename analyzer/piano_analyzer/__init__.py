"""Piano Radio audio analyzer.

Produces Spotify-compatible audio features (the twelve columns in `track_data`) from the
audio itself, plus the things Spotify never exposed and this site needs: whether a track
is piano music, whether it has vocals, and whether it is solo piano or piano with other
instruments.
"""

# Bump this when a change alters the numbers the analyzer produces. It is stored with every
# result (and is part of the cache key), so tracks analysed by an older version can be
# found and re-run.
__version__ = "1.0.0"
