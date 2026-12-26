#!/usr/bin/env python3
"""Zero-dependency cross-OS offscreen window capture host helper for rigmesh-capture.

Defaults to ``offscreen`` mode on Windows (real desktop, parked past the right
edge of all monitors, no taskbar button, never activated) so GPU plane masters,
render targets, and filters draw accurately — unlike a separate ``hidden`` desktop
where Dream Seeker skips plane masters and render targets.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
from typing import Any

SCHEMA = "rigmesh.capture.host_plan.v1"
WINDOW_MODES = ("offscreen", "hidden", "visible")
BACKENDS = ("auto", "wgc", "ddagrab", "printwindow", "bitblt", "xvfb")


def compute_crop_rect(
    src_w: int,
    src_h: int,
    scale: int,
    out_w: int = 1920,
    out_h: int = 1080,
) -> dict[str, int]:
    """Compute centered integer-scale crop rectangle inside source pane."""
    if src_w <= 0 or src_h <= 0:
        raise ValueError("source dimensions must be positive")
    if scale < 1 or scale > 8:
        raise ValueError("scale must be between 1 and 8")
    if out_w < 64 or out_h < 64:
        raise ValueError("output dimensions must be at least 64x64")

    target_w = max(1, out_w // scale)
    target_h = max(1, out_h // scale)
    crop_w = min(src_w, target_w)
    crop_h = min(src_h, target_h)
    x = max(0, (src_w - crop_w) // 2)
    y = max(0, (src_h - crop_h) // 2)
    return {
        "x": x,
        "y": y,
        "width": crop_w,
        "height": crop_h,
        "scale": scale,
        "out_width": out_w,
        "out_height": out_h,
    }


def compute_offscreen_origin(virtual_right: int, virtual_top: int, margin_px: int = 128) -> tuple[int, int]:
    """Return an (x, y) window origin safely past the right edge of all monitors."""
    return (int(virtual_right) + max(0, int(margin_px)), int(virtual_top))


def build_plan(
    *,
    mode: str = "offscreen",
    backend: str = "auto",
    src_w: int = 992,
    src_h: int = 544,
    scale: int = 4,
    out_w: int = 1920,
    out_h: int = 1080,
    fps: int = 25,
    platform_name: str | None = None,
) -> dict[str, Any]:
    if mode not in WINDOW_MODES:
        raise ValueError(f"unsupported window mode: {mode}")
    if backend not in BACKENDS:
        raise ValueError(f"unsupported capture backend: {backend}")
    if fps < 1 or fps > 120:
        raise ValueError("fps must be between 1 and 120")

    crop = compute_crop_rect(src_w, src_h, scale, out_w, out_h)
    ox, oy = compute_offscreen_origin(1920, 0)
    effective_os = os.name if platform_name is None else platform_name
    if effective_os == "nt":
        if backend == "auto":
            # Windows Graphics Capture (gfxcapture) stalls at 0/1 frames on offscreen-parked
            # windows; reserve auto->wgc for visible windows and default offscreen/hidden to printwindow.
            resolved_backend = "wgc" if mode == "visible" else "printwindow"
        else:
            resolved_backend = backend
    else:
        resolved_backend = "xvfb" if backend == "auto" else backend

    return {
        "schema": SCHEMA,
        "mode": mode,
        "backend": resolved_backend,
        "fps": fps,
        "offscreen_origin_example": {"x": ox, "y": oy},
        "crop": crop,
        "preserves_gpu_plane_masters": mode in ("offscreen", "visible"),
        "provenance": "simulated",
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="rigmesh-capture offscreen host helper")
    parser.add_argument("--mode", default="offscreen", choices=WINDOW_MODES)
    parser.add_argument("--backend", default="auto", choices=BACKENDS)
    parser.add_argument("--src-w", type=int, default=992)
    parser.add_argument("--src-h", type=int, default=544)
    parser.add_argument("--scale", type=int, default=4)
    parser.add_argument("--out-w", type=int, default=1920)
    parser.add_argument("--out-h", type=int, default=1080)
    parser.add_argument("--fps", type=int, default=25)
    parser.add_argument("--dry-run", action="store_true", help="Validate parameters and print JSON capture plan")
    args = parser.parse_args(argv)

    plan = build_plan(
        mode=args.mode,
        backend=args.backend,
        src_w=args.src_w,
        src_h=args.src_h,
        scale=args.scale,
        out_w=args.out_w,
        out_h=args.out_h,
        fps=args.fps,
    )
    print(json.dumps(plan))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
