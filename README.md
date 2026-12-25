# rigmesh-capture

Off-screen window capture, pixel-crisp integer scaling, automated take QA (unique-frame FPS, duplicate-frame holds, photosensitive flash-rate checks at final playback speed), slow-mo beat-grid remapping, and cutlist/reel assembly for **rigmesh** (PHP 8.6 + zero-dependency Python 3 helper).

## Window Mode Safety (`offscreen` vs `hidden`)

- **`offscreen` (default):** Keeps the window on the real desktop, parked past the right edge of all monitors with no taskbar button and never activated. GPU plane masters, render targets, and filters draw exactly as on a visible client (verified for Dream Seeker on BYOND 516.1693).
- **`hidden`:** Separate non-shown desktop. Never flashes, but Dream Seeker skips plane masters and render targets there — use only for checks that do not inspect the rendered map.
- **`visible`:** Standard visible window.

## Components

- **`CaptureSpec`** (`rigmesh.capture.spec.v1`): Capture dimensions, scale (`1..8`), FPS, duration, `slow_mo_factor`, window mode, backend (`auto`/`wgc`/`ddagrab`/`printwindow`/`xvfb`), and exact centered integer crop calculation.
- **`FfmpegCommandBuilder`**: Array-form (shell-free) `ffmpeg` builders for nearest-neighbor scaling, slow-mo `setpts` time remapping, concat reel assembly, contact sheets, `framemd5`, and `signalstats` luma probing.
- **`TakeQualityAnalyzer` & `TakeQualityReport`** (`rigmesh.capture.qc.v1`): Parses `framemd5` and `signalstats` output to enforce unique-frame FPS (`>= 22` default), max duplicate-frame hold (`<= 2` default), and photosensitive flash rate (`<= 3 Hz` default) evaluated at **final playback speed**.
- **`BeatGrid` & `CutlistPlanner`** (`rigmesh.capture.cutlist.v1`): Deterministic BPM/bar timing math, slow-mo capture duration calculation, and non-overlapping ordered reel cutlists.
- **`CaptureJobRunner`**: `rigmesh-jobs` `JobRunnerInterface` implementation executing `capture.qa`, `capture.remap`, `capture.contact_sheet`, and `capture.assemble` workloads with sanitized artifact metadata attachment.
- **`python/rigmesh_capture_host.py`**: Zero-dep Python 3 stdlib helper for centered crop math, off-screen origin placement, `--dry-run` plan validation, and Windows ctypes Job Object / offscreen window placement.

## Verification

```bash
composer install
composer test
python3 -m unittest discover -s python -v
```

## License

MIT — see [LICENSE](LICENSE).
