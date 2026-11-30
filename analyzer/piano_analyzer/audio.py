"""Getting audio into memory: fetch (yt-dlp) and decode (ffmpeg).

Nothing is kept. A remote source is downloaded to a temporary directory, decoded, and the
file is deleted before the analysis starts.
"""

from __future__ import annotations

import os
import re
import shutil
import subprocess
import tempfile
from dataclasses import dataclass

import numpy as np

# Rate used for the signal-processing features. 22.05 kHz keeps everything up to 11 kHz,
# which covers the piano's range and the brightness measures, at half the cost of 44.1 kHz.
ANALYSIS_SR = 22050

# Analyse at most this much of a track. Longer uploads are almost always mixes or
# compilations, which the crawler filters out before they get here.
DEFAULT_MAX_SECONDS = 20 * 60

_URL = re.compile(r"^https?://", re.I)
_YOUTUBE_ID = re.compile(r"(?:v=|youtu\.be/|/shorts/|/embed/)([A-Za-z0-9_-]{11})")
_SOUNDCLOUD_ID = re.compile(r"api(?:-v2)?\.soundcloud\.com/tracks/(?:soundcloud(?:%3A|:)tracks(?:%3A|:))?(\d+)", re.I)


class AudioError(RuntimeError):
    """The source couldn't be fetched or decoded."""


@dataclass
class Audio:
    stereo: np.ndarray  # shape (samples, channels), float32, ANALYSIS_SR
    mono: np.ndarray  # shape (samples,), float32, ANALYSIS_SR
    sr: int
    duration: float  # seconds analysed
    truncated: bool  # True when the source was longer than max_seconds


def is_url(source: str) -> bool:
    return bool(_URL.match(source))


def source_id(source: str) -> str:
    """A stable identifier for caching: the YouTube or SoundCloud id, the URL, or path + size + mtime."""
    if is_url(source):
        match = _YOUTUBE_ID.search(source)
        if match:
            return f"youtube:{match.group(1)}"
        match = _SOUNDCLOUD_ID.search(source)
        return f"soundcloud:{match.group(1)}" if match else f"url:{source}"
    stat = os.stat(source)
    return f"file:{os.path.abspath(source)}:{stat.st_size}:{int(stat.st_mtime)}"


def fetch(source: str, workdir: str, ytdlp: str = "yt-dlp", cookies: str | None = None,
          timeout: int = 600) -> str:
    """Return a local path for `source`, downloading it into `workdir` if it's a URL."""
    if not is_url(source):
        if not os.path.isfile(source):
            raise AudioError(f"File not found: {source}")
        return source

    if shutil.which(ytdlp) is None and not os.path.isfile(ytdlp):
        raise AudioError(f"yt-dlp not found (looked for '{ytdlp}'). Install it or set YTDLP_BIN.")

    cmd = [
        ytdlp, "--quiet", "--no-warnings", "--no-playlist", "--no-progress",
        # Audio only, and a modest bitrate: the features don't change above ~128 kbps.
        "--format", "bestaudio[abr<=160]/bestaudio/best",
        "--match-filter", "!is_live",
        "--max-filesize", "300M",
        "--socket-timeout", "30",
        "--output", os.path.join(workdir, "%(id)s.%(ext)s"),
        "--print", "after_move:filepath",
    ]
    if cookies:
        cmd += ["--cookies", cookies]
    cmd.append(source)

    try:
        result = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)
    except subprocess.TimeoutExpired as exc:
        raise AudioError(f"Download timed out after {timeout}s") from exc

    path = result.stdout.strip().splitlines()[-1] if result.stdout.strip() else ""
    if result.returncode != 0 or not os.path.isfile(path):
        message = (result.stderr or result.stdout).strip().splitlines()
        raise AudioError("Download failed: " + (message[-1] if message else "no output from yt-dlp"))
    return path


def decode(path: str, sr: int = ANALYSIS_SR, max_seconds: float = DEFAULT_MAX_SECONDS) -> Audio:
    """Decode any format ffmpeg understands to float32 stereo at `sr`."""
    # Ask for a little more than the limit so we can tell whether the source was longer.
    cmd = [
        "ffmpeg", "-v", "error", "-nostdin", "-i", path,
        "-t", str(max_seconds + 1), "-vn", "-f", "f32le", "-ac", "2", "-ar", str(sr), "-",
    ]
    try:
        result = subprocess.run(cmd, capture_output=True, timeout=300)
    except FileNotFoundError as exc:
        raise AudioError("ffmpeg not found. Install ffmpeg.") from exc
    except subprocess.TimeoutExpired as exc:
        raise AudioError("ffmpeg timed out while decoding") from exc

    if result.returncode != 0 or not result.stdout:
        message = result.stderr.decode("utf-8", "replace").strip().splitlines()
        raise AudioError("Could not decode audio: " + (message[-1] if message else "no audio stream"))

    stereo = np.frombuffer(result.stdout, dtype=np.float32).reshape(-1, 2)
    limit = int(max_seconds * sr)
    truncated = len(stereo) > limit
    if truncated:
        stereo = stereo[:limit]
    if len(stereo) < sr:
        raise AudioError("Audio is shorter than one second")

    mono = stereo.mean(axis=1)
    return Audio(stereo=stereo, mono=mono, sr=sr, duration=len(mono) / sr, truncated=truncated)


def load(source: str, ytdlp: str = "yt-dlp", cookies: str | None = None,
         max_seconds: float = DEFAULT_MAX_SECONDS) -> Audio:
    """Fetch and decode `source`. Downloaded files are removed before returning."""
    with tempfile.TemporaryDirectory(prefix="piano-analyzer-") as workdir:
        path = fetch(source, workdir, ytdlp=ytdlp, cookies=cookies)
        return decode(path, max_seconds=max_seconds)
