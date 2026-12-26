#!/usr/bin/env python3
"""Zero-dependency cross-OS offscreen window capture host helper for rigmesh-capture.

Defaults to ``offscreen`` mode on Windows (real desktop, parked past the right
edge of all monitors, no taskbar button, never activated) so GPU plane masters,
render targets, and filters draw accurately — unlike a separate ``hidden`` desktop
where Dream Seeker skips plane masters and render targets.

When an active Windows virtual display (e.g. Parsec Virtual Display, Virtual Desktop
Monitor, Meta Virtual Monitor, or IddSampleDriver) is attached, ``build_plan`` can
auto-select ``ddagrab`` (DXGI Desktop Duplication) targeting that virtual monitor to
avoid ``PrintWindow`` synchronous GDI readback stalls while staying off physical screens.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import sys
from typing import Any

SCHEMA = "rigmesh.capture.host_plan.v1"
DISPLAYS_SCHEMA = "rigmesh.capture.virtual_displays.v1"
WINDOW_MODES = ("offscreen", "hidden", "visible")
BACKENDS = ("auto", "wgc", "ddagrab", "printwindow", "bitblt", "xvfb")

VIRTUAL_ADAPTER_PATTERNS = (
    re.compile(r"indirect[\s_-]+display", re.IGNORECASE),
    re.compile(r"\biddsampledriver\b", re.IGNORECASE),
    re.compile(r"\bidd[\s_-]+(?:sample[\s_-]+)?driver\b", re.IGNORECASE),
    re.compile(r"\bvirtual[\s_-]+display\b", re.IGNORECASE),
    re.compile(r"\bvirtual[\s_-]+monitor\b", re.IGNORECASE),
    re.compile(r"\bparsec[\s_-]+virtual\b", re.IGNORECASE),
    re.compile(r"\bsunshine[\s_-]+virtual\b", re.IGNORECASE),
    re.compile(r"\bvirtual(?:-\d+|\d+)\b", re.IGNORECASE),
    re.compile(r"\bvkms\b", re.IGNORECASE),
    re.compile(r"\bdummy\b", re.IGNORECASE),
    re.compile(r"\busbmmidd\b", re.IGNORECASE),
    re.compile(r"\bmttvdd\b", re.IGNORECASE),
    re.compile(r"\bvirtual[\s_-]*dd\b", re.IGNORECASE),
    re.compile(r"\bvirtual[\s_-]+desktop[\s_-]+monitor\b", re.IGNORECASE),
)


def is_virtual_adapter_name(name: str) -> bool:
    """Return True if a display adapter/monitor descriptor matches known virtual/IDD drivers."""
    if not name or not name.strip():
        return False
    return any(p.search(name) is not None for p in VIRTUAL_ADAPTER_PATTERNS)


def detect_windows_displays() -> dict[str, Any]:
    """Enumerate attached Windows monitors and installed virtual display adapters (zero dependencies)."""
    if os.name != "nt":
        return {
            "schema": DISPLAYS_SCHEMA,
            "attached_monitors": [],
            "installed_virtual_adapters": [],
            "provenance": "simulated",
        }

    import ctypes as c
    from ctypes import wintypes as w

    u32 = c.WinDLL("user32", use_last_error=True)

    class DISPLAY_DEVICEW(c.Structure):
        _fields_ = [
            ("cb", w.DWORD),
            ("DeviceName", w.WCHAR * 32),
            ("DeviceString", w.WCHAR * 128),
            ("StateFlags", w.DWORD),
            ("DeviceID", w.WCHAR * 128),
            ("DeviceKey", w.WCHAR * 128),
        ]

    class MONITORINFOEXW(c.Structure):
        _fields_ = [
            ("cbSize", w.DWORD),
            ("rcMonitor", w.RECT),
            ("rcWork", w.RECT),
            ("dwFlags", w.DWORD),
            ("szDevice", w.WCHAR * 32),
        ]

    adapter_by_device: dict[str, str] = {}
    installed_virtual: list[str] = []
    seen_virtual: set[str] = set()
    idx = 0
    while True:
        dd = DISPLAY_DEVICEW()
        dd.cb = c.sizeof(dd)
        if not u32.EnumDisplayDevicesW(None, idx, c.byref(dd), 0):
            break
        adapter_by_device[dd.DeviceName] = dd.DeviceString
        if is_virtual_adapter_name(dd.DeviceString) and dd.DeviceString not in seen_virtual:
            seen_virtual.add(dd.DeviceString)
            installed_virtual.append(dd.DeviceString)
        idx += 1

    attached: list[dict[str, Any]] = []
    ENUM_PROC = c.WINFUNCTYPE(c.c_int, c.c_void_p, c.c_void_p, c.POINTER(w.RECT), c.c_void_p)

    def _cb(hmon: Any, _hdc: Any, _rect: Any, _data: Any) -> int:
        mi = MONITORINFOEXW()
        mi.cbSize = c.sizeof(mi)
        if u32.GetMonitorInfoW(c.c_void_p(hmon), c.byref(mi)):
            r = mi.rcMonitor
            adapter = adapter_by_device.get(mi.szDevice, "")
            attached.append({
                "output_idx": len(attached),
                "device": mi.szDevice,
                "adapter": adapter,
                "left": int(r.left),
                "top": int(r.top),
                "width": int(r.right - r.left),
                "height": int(r.bottom - r.top),
                "is_primary": bool(mi.dwFlags & 1),
                "is_virtual": is_virtual_adapter_name(adapter) or is_virtual_adapter_name(mi.szDevice),
            })
        return 1

    u32.EnumDisplayMonitors(None, None, ENUM_PROC(_cb), None)
    return {
        "schema": DISPLAYS_SCHEMA,
        "attached_monitors": attached,
        "installed_virtual_adapters": installed_virtual,
        "provenance": "measured",
    }


def select_virtual_monitor(
    displays: dict[str, Any],
    *,
    requested_idx: int | None = None,
    allow_physical: bool = False,
) -> dict[str, Any] | None:
    """Select an attached virtual monitor (refusing physical monitors unless allow_physical=True)."""
    monitors = displays.get("attached_monitors") or []
    if requested_idx is not None:
        for mon in monitors:
            if int(mon.get("output_idx", -1)) == requested_idx:
                if mon.get("is_virtual") or allow_physical:
                    return dict(mon)
                return None
        return None
    for mon in monitors:
        if mon.get("is_virtual"):
            return dict(mon)
    return None


def build_ddagrab_filter(
    *,
    output_idx: int,
    offset_x: int,
    offset_y: int,
    width: int,
    height: int,
    fps: int = 25,
    scale: int = 1,
    out_w: int = 1920,
    out_h: int = 1080,
    draw_mouse: bool = False,
) -> str:
    """Build an ffmpeg DXGI Desktop Duplication (ddagrab) filtergraph string."""
    if output_idx < 0:
        raise ValueError("output_idx must be non-negative")
    if offset_x < 0 or offset_y < 0:
        raise ValueError("offset_x and offset_y must be non-negative")
    if width < 64 or height < 64:
        raise ValueError("capture width and height must be at least 64")
    if fps < 1 or fps > 120:
        raise ValueError("fps must be between 1 and 120")

    base = (
        f"ddagrab=output_idx={output_idx}:framerate={fps}"
        f":offset_x={offset_x}:offset_y={offset_y}"
        f":video_size={width}x{height}:draw_mouse={1 if draw_mouse else 0}"
        f",hwdownload,format=bgra"
    )
    if scale > 1 or width != out_w or height != out_h:
        return f"{base},scale={out_w}:{out_h}:flags=neighbor"
    return base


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
    virtual_monitor: dict[str, Any] | None = None,
    ddagrab_output_idx: int | None = None,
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
            if mode == "offscreen" and virtual_monitor is not None:
                # Attached virtual display enables zero-copy DXGI Desktop Duplication off physical monitors.
                resolved_backend = "ddagrab"
            elif mode == "visible":
                resolved_backend = "wgc"
            else:
                # WGC (gfxcapture) stalls 0/1 frames on offscreen-parked windows without a virtual monitor.
                resolved_backend = "printwindow"
        else:
            resolved_backend = backend
    else:
        resolved_backend = "xvfb" if backend == "auto" else backend

    window_origin = (
        {"x": int(virtual_monitor["left"]), "y": int(virtual_monitor["top"])}
        if virtual_monitor is not None and resolved_backend == "ddagrab"
        else {"x": ox, "y": oy}
    )

    plan: dict[str, Any] = {
        "schema": SCHEMA,
        "mode": mode,
        "backend": resolved_backend,
        "fps": fps,
        "offscreen_origin_example": {"x": ox, "y": oy},
        "window_origin": window_origin,
        "crop": crop,
        "preserves_gpu_plane_masters": mode in ("offscreen", "visible"),
        "provenance": "simulated",
    }

    if resolved_backend == "ddagrab":
        idx = int(virtual_monitor["output_idx"]) if virtual_monitor is not None else int(ddagrab_output_idx or 0)
        plan["ddagrab_output_idx"] = idx
        plan["virtual_monitor"] = virtual_monitor
        plan["ddagrab_filter"] = build_ddagrab_filter(
            output_idx=idx,
            offset_x=crop["x"],
            offset_y=crop["y"],
            width=crop["width"],
            height=crop["height"],
            fps=fps,
            scale=scale,
            out_w=out_w,
            out_h=out_h,
        )

    return plan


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
    parser.add_argument("--ddagrab-output", type=int, default=None, help="Explicit DXGI output_idx for ddagrab")
    parser.add_argument("--auto-virtual-monitor", action="store_true", help="Detect attached Windows virtual monitor for automatic ddagrab")
    parser.add_argument("--detect-virtual-display", action="store_true", help="Inspect attached monitors and installed virtual display adapters")
    parser.add_argument("--dry-run", action="store_true", help="Validate parameters and print JSON capture plan")
    args = parser.parse_args(argv)

    if args.detect_virtual_display:
        displays = detect_windows_displays()
        displays["selected_virtual_monitor"] = select_virtual_monitor(displays)
        print(json.dumps(displays))
        return 0

    vmon = None
    if args.auto_virtual_monitor:
        vmon = select_virtual_monitor(detect_windows_displays(), requested_idx=args.ddagrab_output)

    plan = build_plan(
        mode=args.mode,
        backend=args.backend,
        src_w=args.src_w,
        src_h=args.src_h,
        scale=args.scale,
        out_w=args.out_w,
        out_h=args.out_h,
        fps=args.fps,
        virtual_monitor=vmon,
        ddagrab_output_idx=args.ddagrab_output,
    )
    print(json.dumps(plan))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
