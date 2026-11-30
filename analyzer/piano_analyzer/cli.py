"""Command line entry point.

    python -m piano_analyzer analyze <file-or-url> [...]   one JSON object per line, per source
    python -m piano_analyzer calibrate --input rows.jsonl  fit to Spotify's scale
    python -m piano_analyzer doctor                        check the installation
"""

from __future__ import annotations

import argparse
import json
import os
import shutil
import sys

from . import __version__


def _listen_options(args) -> dict:
    return {
        "cache_dir": args.cache_dir,
        "ytdlp": args.ytdlp,
        "cookies": args.cookies,
        "max_seconds": args.max_seconds,
        "max_windows": args.max_windows,
    }


def _add_listen_arguments(parser) -> None:
    parser.add_argument("--cache-dir", default=os.environ.get("PIANO_ANALYZER_CACHE"),
                        help="Directory for cached analyses (no audio is stored).")
    parser.add_argument("--ytdlp", default=os.environ.get("YTDLP_BIN", "yt-dlp"))
    parser.add_argument("--cookies", default=os.environ.get("YTDLP_COOKIES"),
                        help="Cookies file passed to yt-dlp, if YouTube asks you to sign in.")
    parser.add_argument("--max-seconds", type=float, default=1200.0)
    parser.add_argument("--max-windows", type=int, default=None,
                        help="Tag at most this many 10 s windows per track (faster, less thorough).")


def cmd_analyze(args) -> int:
    from . import features, pipeline

    thresholds = json.loads(args.thresholds) if args.thresholds else None
    calibration = None if args.no_calibration else features.load_calibration(args.calibration)

    sources = list(args.sources)
    if args.stdin:
        sources += [line.strip() for line in sys.stdin if line.strip()]

    failures = 0
    for source in sources:
        try:
            result = pipeline.analyze(source, thresholds=thresholds, calibration=calibration,
                                      **_listen_options(args))
        except Exception as exc:
            failures += 1
            result = {"source": source, "error": str(exc), "analyzer_version": __version__}
        # One line per source, flushed, so a caller can read results as they finish.
        print(json.dumps(result, indent=2 if args.pretty else None), flush=True)
    return 1 if failures == len(sources) and sources else 0


def cmd_calibrate(args) -> int:
    from . import calibrate, features

    output = args.output or features.calibration_path()
    os.makedirs(os.path.dirname(os.path.abspath(output)), exist_ok=True)
    print(json.dumps(calibrate.run(args.input, output, **_listen_options(args)), indent=2))
    return 0


def cmd_doctor(args) -> int:
    from . import features

    checks = {"analyzer_version": __version__}
    checks["ffmpeg"] = shutil.which("ffmpeg") or "MISSING"
    checks["yt-dlp"] = shutil.which(args.ytdlp) or (args.ytdlp if os.path.isfile(args.ytdlp) else "MISSING")
    # Not fatal, but yt-dlp warns that reading YouTube without a JavaScript runtime is
    # deprecated and may miss formats. It looks for deno by default.
    checks["deno"] = shutil.which("deno") or "not found (yt-dlp recommends it for YouTube)"
    try:
        from . import tagger
        checks["model"] = f"{tagger.model_id()} ({len(tagger.labels())} classes)"
    except Exception as exc:
        checks["model"] = f"FAILED: {exc}"
    calibration = features.load_calibration()
    checks["calibration"] = (f"fitted with analyzer {calibration['analyzer_version']}"
                             if calibration else "none (perceptual features are estimates)")
    print(json.dumps(checks, indent=2))
    return 1 if any("MISSING" in str(v) or "FAILED" in str(v) for v in checks.values()) else 0


def main(argv=None) -> int:
    parser = argparse.ArgumentParser(prog="piano_analyzer", description=__doc__,
                                     formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--version", action="version", version=__version__)
    commands = parser.add_subparsers(dest="command", required=True)

    analyze = commands.add_parser("analyze", help="Analyse files or URLs.")
    analyze.add_argument("sources", nargs="*")
    analyze.add_argument("--stdin", action="store_true", help="Also read sources from stdin, one per line.")
    analyze.add_argument("--thresholds", help="JSON object overriding the accept/reject thresholds.")
    analyze.add_argument("--calibration", help="Path to a calibration file.")
    analyze.add_argument("--no-calibration", action="store_true")
    analyze.add_argument("--pretty", action="store_true")
    _add_listen_arguments(analyze)
    analyze.set_defaults(run=cmd_analyze)

    calibrate = commands.add_parser("calibrate", help="Fit the perceptual features to Spotify's scale.")
    calibrate.add_argument("--input", required=True,
                           help='JSON lines: {"source": url-or-path, "targets": {"energy": 0.2, ...}}')
    calibrate.add_argument("--output")
    _add_listen_arguments(calibrate)
    calibrate.set_defaults(run=cmd_calibrate)

    doctor = commands.add_parser("doctor", help="Check that everything needed is installed.")
    doctor.add_argument("--ytdlp", default=os.environ.get("YTDLP_BIN", "yt-dlp"))
    doctor.set_defaults(run=cmd_doctor)

    args = parser.parse_args(argv)
    return args.run(args)


if __name__ == "__main__":
    sys.exit(main())
