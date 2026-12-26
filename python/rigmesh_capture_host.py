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
import contextlib
import json
import os
import re
import struct
import sys
import threading
import time
from typing import Any, Callable, Iterator

SCHEMA = "rigmesh.capture.host_plan.v1"
DISPLAYS_SCHEMA = "rigmesh.capture.virtual_displays.v1"
PARSEC_VDD_SCHEMA = "rigmesh.capture.parsec_vdd.v1"
WINDOW_MODES = ("offscreen", "hidden", "visible")
BACKENDS = ("auto", "wgc", "ddagrab", "printwindow", "bitblt", "xvfb")

PARSEC_VDD_GUID = (0x00B41627, 0x04C4, 0x429E, (0xA2, 0x6E, 0x02, 0x65, 0xCF, 0x50, 0xC8, 0xFA))
PARSEC_VDD_IOCTL_ADD = 0x0022E004
PARSEC_VDD_IOCTL_REMOVE = 0x0022A008
PARSEC_VDD_IOCTL_UPDATE = 0x0022A00C
PARSEC_VDD_IOCTL_VERSION = 0x0022E010
PARSEC_VDD_IOCTL_BUF_LEN = 32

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


def encode_parsec_remove_payload(disp_idx: int) -> bytes:
    """Encode the 32-byte IOCTL_REMOVE input buffer (big-endian uint16 display index)."""
    if disp_idx < 0 or disp_idx > 0xFFFF:
        raise ValueError(f"Parsec display index out of range: {disp_idx}")
    return struct.pack(">H", disp_idx) + (b"\x00" * (PARSEC_VDD_IOCTL_BUF_LEN - 2))


def find_parsec_vdd_device_path() -> str | None:
    """Return the active Parsec Virtual Display Adapter device interface path on Windows, or None."""
    if os.name != "nt":
        return None

    import ctypes as c
    from ctypes import wintypes as w

    class _GUID(c.Structure):
        _fields_ = [
            ("Data1", w.DWORD),
            ("Data2", w.WORD),
            ("Data3", w.WORD),
            ("Data4", c.c_ubyte * 8),
        ]

    class _SP_DEVICE_INTERFACE_DATA(c.Structure):
        _fields_ = [
            ("cbSize", w.DWORD),
            ("InterfaceClassGuid", _GUID),
            ("Flags", w.DWORD),
            ("Reserved", c.c_size_t),
        ]

    setupapi = c.WinDLL("setupapi", use_last_error=True)
    setupapi.SetupDiGetClassDevsW.restype = c.c_void_p
    setupapi.SetupDiGetClassDevsW.argtypes = [c.POINTER(_GUID), w.LPCWSTR, w.HWND, w.DWORD]
    setupapi.SetupDiEnumDeviceInterfaces.restype = w.BOOL
    setupapi.SetupDiEnumDeviceInterfaces.argtypes = [
        c.c_void_p, c.c_void_p, c.POINTER(_GUID), w.DWORD, c.POINTER(_SP_DEVICE_INTERFACE_DATA),
    ]
    setupapi.SetupDiGetDeviceInterfaceDetailW.restype = w.BOOL
    setupapi.SetupDiGetDeviceInterfaceDetailW.argtypes = [
        c.c_void_p, c.POINTER(_SP_DEVICE_INTERFACE_DATA), c.c_void_p, w.DWORD, c.POINTER(w.DWORD), c.c_void_p,
    ]
    setupapi.SetupDiDestroyDeviceInfoList.restype = w.BOOL
    setupapi.SetupDiDestroyDeviceInfoList.argtypes = [c.c_void_p]

    guid = _GUID(PARSEC_VDD_GUID[0], PARSEC_VDD_GUID[1], PARSEC_VDD_GUID[2], (c.c_ubyte * 8)(*PARSEC_VDD_GUID[3]))
    # DIGCF_PRESENT | DIGCF_DEVICEINTERFACE
    hdev = setupapi.SetupDiGetClassDevsW(c.byref(guid), None, None, 0x02 | 0x10)
    invalid = c.c_void_p(-1).value
    if not hdev or hdev == invalid:
        return None

    try:
        did = _SP_DEVICE_INTERFACE_DATA()
        did.cbSize = c.sizeof(did)
        if not setupapi.SetupDiEnumDeviceInterfaces(hdev, None, c.byref(guid), 0, c.byref(did)):
            return None
        req = w.DWORD(0)
        setupapi.SetupDiGetDeviceInterfaceDetailW(hdev, c.byref(did), None, 0, c.byref(req), None)
        if req.value < 8:
            return None
        buf = c.create_string_buffer(req.value)
        detail_cb = 8 if c.sizeof(c.c_void_p) == 8 else 6
        struct.pack_into("<I", buf, 0, detail_cb)
        if not setupapi.SetupDiGetDeviceInterfaceDetailW(hdev, c.byref(did), buf, req.value, None, None):
            return None
        return c.wstring_at(c.addressof(buf) + 4)
    finally:
        setupapi.SetupDiDestroyDeviceInfoList(hdev)


def _parsec_vdd_winapi() -> tuple[Any, Any]:
    import ctypes as c
    from ctypes import wintypes as w

    class _OVERLAPPED(c.Structure):
        _fields_ = [
            ("Internal", c.c_size_t),
            ("InternalHigh", c.c_size_t),
            ("Offset", w.DWORD),
            ("OffsetHigh", w.DWORD),
            ("hEvent", c.c_void_p),
        ]

    k32 = c.WinDLL("kernel32", use_last_error=True)
    k32.CreateFileW.restype = c.c_void_p
    k32.CreateFileW.argtypes = [w.LPCWSTR, w.DWORD, w.DWORD, c.c_void_p, w.DWORD, w.DWORD, c.c_void_p]
    k32.CreateEventW.restype = c.c_void_p
    k32.CreateEventW.argtypes = [c.c_void_p, w.BOOL, w.BOOL, w.LPCWSTR]
    k32.DeviceIoControl.restype = w.BOOL
    k32.DeviceIoControl.argtypes = [
        c.c_void_p, w.DWORD, c.c_void_p, w.DWORD, c.c_void_p, w.DWORD, c.POINTER(w.DWORD), c.POINTER(_OVERLAPPED),
    ]
    k32.WaitForSingleObject.restype = w.DWORD
    k32.WaitForSingleObject.argtypes = [c.c_void_p, w.DWORD]
    k32.GetOverlappedResult.restype = w.BOOL
    k32.GetOverlappedResult.argtypes = [c.c_void_p, c.POINTER(_OVERLAPPED), c.POINTER(w.DWORD), w.BOOL]
    k32.CloseHandle.restype = w.BOOL
    k32.CloseHandle.argtypes = [c.c_void_p]
    return k32, _OVERLAPPED


def _parsec_ioctl(handle: int, code: int, payload: bytes, out_len: int = 0, timeout_ms: int = 5000) -> bytes:
    import ctypes as c
    from ctypes import wintypes as w

    k32, ov_cls = _parsec_vdd_winapi()
    event = k32.CreateEventW(None, True, False, None)
    if not event:
        raise OSError(f"CreateEventW failed ({c.get_last_error()})")
    try:
        ov = ov_cls()
        ov.hEvent = event
        in_buf = c.create_string_buffer(payload, len(payload))
        out_buf = c.create_string_buffer(out_len) if out_len > 0 else None
        returned = w.DWORD(0)
        ok = k32.DeviceIoControl(
            handle,
            code,
            in_buf,
            len(payload),
            out_buf,
            out_len,
            c.byref(returned),
            c.byref(ov),
        )
        if not ok:
            err = c.get_last_error()
            if err != 997:  # ERROR_IO_PENDING
                raise OSError(f"Parsec VDD IOCTL 0x{code:08x} failed (winerr={err})")
            wait_res = k32.WaitForSingleObject(event, timeout_ms)
            if wait_res != 0:
                raise TimeoutError(f"Parsec VDD IOCTL 0x{code:08x} wait returned {wait_res}")
            if not k32.GetOverlappedResult(handle, c.byref(ov), c.byref(returned), False):
                raise OSError(f"Parsec VDD IOCTL 0x{code:08x} overlapped error ({c.get_last_error()})")
        return out_buf.raw[: returned.value] if out_buf is not None else b""
    finally:
        k32.CloseHandle(event)


def probe_parsec_vdd() -> dict[str, Any]:
    """Read-only probe checking whether Parsec Virtual Display Adapter is reachable without attaching a monitor."""
    if os.name != "nt":
        return {"schema": PARSEC_VDD_SCHEMA, "available": False, "version": None, "provenance": "simulated"}
    path = find_parsec_vdd_device_path()
    if not path:
        return {"schema": PARSEC_VDD_SCHEMA, "available": False, "version": None, "provenance": "measured"}

    import ctypes as c

    k32, _ = _parsec_vdd_winapi()
    handle = k32.CreateFileW(path, 0xC0000000, 0x3, None, 3, 0x40000080, None)
    invalid = c.c_void_p(-1).value
    if not handle or handle == invalid:
        return {
            "schema": PARSEC_VDD_SCHEMA,
            "available": False,
            "version": None,
            "error": f"CreateFileW failed (winerr={c.get_last_error()})",
            "provenance": "measured",
        }
    try:
        raw = _parsec_ioctl(handle, PARSEC_VDD_IOCTL_VERSION, b"\x00" * PARSEC_VDD_IOCTL_BUF_LEN, out_len=4)
        ver = struct.unpack("<I", raw[:4])[0] if len(raw) >= 4 else None
        return {"schema": PARSEC_VDD_SCHEMA, "available": True, "version": ver, "provenance": "measured"}
    except OSError as exc:
        return {"schema": PARSEC_VDD_SCHEMA, "available": False, "version": None, "error": str(exc), "provenance": "measured"}
    finally:
        k32.CloseHandle(handle)


class ParsecVirtualDisplay:
    """Context manager that temporarily attaches a Parsec Virtual Display and cleanly unplugs it on exit.

    Requires no UAC elevation on Windows when Parsec Virtual Display Adapter is installed.
    A daemon thread sends ``IOCTL_UPDATE`` every 100 ms; if the process terminates unexpectedly,
    the driver's built-in dead-man's switch automatically unplugs the virtual display.
    """

    def __init__(
        self,
        *,
        timeout_s: float = 5.0,
        settle_s: float = 0.25,
        keepalive_s: float = 0.1,
    ) -> None:
        self.timeout_s = float(timeout_s)
        self.settle_s = float(settle_s)
        self.keepalive_s = float(keepalive_s)
        self._handle: int | None = None
        self._disp_idx: int | None = None
        self._stop = threading.Event()
        self._lock = threading.Lock()
        self._thread: threading.Thread | None = None
        self.monitor: dict[str, Any] | None = None

    def _keepalive_loop(self) -> None:
        payload = b"\x00" * PARSEC_VDD_IOCTL_BUF_LEN
        while not self._stop.wait(self.keepalive_s):
            with self._lock:
                if self._handle is None:
                    break
                try:
                    _parsec_ioctl(self._handle, PARSEC_VDD_IOCTL_UPDATE, payload, out_len=0, timeout_ms=2000)
                except OSError:
                    break

    def __enter__(self) -> ParsecVirtualDisplay:
        if os.name != "nt":
            raise RuntimeError("ParsecVirtualDisplay is only supported on Windows")
        path = find_parsec_vdd_device_path()
        if not path:
            raise RuntimeError("Parsec Virtual Display Adapter device interface not found")

        import ctypes as c

        k32, _ = _parsec_vdd_winapi()
        before_devices = {
            m.get("device") for m in (detect_windows_displays().get("attached_monitors") or []) if m.get("is_virtual")
        }
        handle = k32.CreateFileW(path, 0xC0000000, 0x3, None, 3, 0x40000080, None)
        invalid = c.c_void_p(-1).value
        if not handle or handle == invalid:
            raise OSError(f"Failed to open Parsec VDD device (winerr={c.get_last_error()})")
        self._handle = int(handle)
        try:
            raw = _parsec_ioctl(
                self._handle, PARSEC_VDD_IOCTL_ADD, b"\x00" * PARSEC_VDD_IOCTL_BUF_LEN, out_len=4,
            )
            if len(raw) < 4:
                raise RuntimeError("Parsec VDD IOCTL_ADD did not return a display index")
            self._disp_idx = int(struct.unpack("<I", raw[:4])[0])
            _parsec_ioctl(self._handle, PARSEC_VDD_IOCTL_UPDATE, b"\x00" * PARSEC_VDD_IOCTL_BUF_LEN, out_len=0)
            self._stop.clear()
            self._thread = threading.Thread(target=self._keepalive_loop, daemon=True, name="parsec-vdd-keepalive")
            self._thread.start()

            deadline = time.monotonic() + self.timeout_s
            found: dict[str, Any] | None = None
            while time.monotonic() < deadline:
                displays = detect_windows_displays()
                monitors = displays.get("attached_monitors") or []
                for mon in monitors:
                    if mon.get("is_virtual") and mon.get("device") not in before_devices:
                        found = dict(mon)
                        break
                if found is None:
                    found = select_virtual_monitor(displays)
                if found is not None:
                    break
                time.sleep(0.1)
            if found is None:
                raise TimeoutError(f"Parsec Virtual Display did not appear within {self.timeout_s:.1f}s")
            if self.settle_s > 0:
                time.sleep(self.settle_s)
            # Re-read monitor geometry after settle so output_idx and rect match DXGI enumeration.
            refreshed = detect_windows_displays()
            for mon in refreshed.get("attached_monitors") or []:
                if mon.get("device") == found.get("device"):
                    found = dict(mon)
                    break
            self.monitor = found
            return self
        except Exception:
            self.close()
            raise

    def close(self) -> None:
        self._stop.set()
        if self._thread is not None and self._thread.is_alive():
            self._thread.join(timeout=2.0)
        self._thread = None

        detached_device = self.monitor.get("device") if self.monitor else None
        with self._lock:
            handle = self._handle
            disp_idx = self._disp_idx
            self._handle = None
            self._disp_idx = None
            if handle is not None:
                k32, _ = _parsec_vdd_winapi()
                try:
                    if disp_idx is not None:
                        _parsec_ioctl(handle, PARSEC_VDD_IOCTL_REMOVE, encode_parsec_remove_payload(disp_idx), out_len=0)
                except OSError:
                    pass
                finally:
                    k32.CloseHandle(handle)
        self.monitor = None
        if detached_device and os.name == "nt":
            deadline = time.monotonic() + 2.0
            while time.monotonic() < deadline:
                devices = {m.get("device") for m in (detect_windows_displays().get("attached_monitors") or [])}
                if detached_device not in devices:
                    break
                time.sleep(0.05)

    def __exit__(self, exc_type: Any, exc: Any, tb: Any) -> None:
        self.close()


@contextlib.contextmanager
def ensure_virtual_monitor(
    *,
    requested_idx: int | None = None,
    allow_physical: bool = False,
    auto_attach_parsec: bool = True,
    timeout_s: float = 5.0,
    detect_fn: Callable[[], dict[str, Any]] | None = None,
    parsec_path_fn: Callable[[], str | None] | None = None,
    parsec_factory: Callable[..., Any] | None = None,
) -> Iterator[dict[str, Any]]:
    """Yield an attached virtual monitor, temporarily attaching Parsec VDD if available and needed."""
    detect = detect_fn or detect_windows_displays
    displays = detect()
    mon = select_virtual_monitor(displays, requested_idx=requested_idx, allow_physical=allow_physical)
    if mon is not None:
        yield mon
        return

    find_path = parsec_path_fn or find_parsec_vdd_device_path
    if auto_attach_parsec and requested_idx is None and find_path() is not None:
        factory = parsec_factory or ParsecVirtualDisplay
        with factory(timeout_s=timeout_s) as vdd:
            if not getattr(vdd, "monitor", None):
                raise RuntimeError("Parsec Virtual Display attached without a monitor descriptor")
            yield dict(vdd.monitor)
            return

    installed = displays.get("installed_virtual_adapters") or []
    raise RuntimeError(
        "No attached virtual monitor found for ddagrab "
        f"(installed virtual adapters: {installed or 'none'}). "
        "Attach a virtual display (e.g. Parsec Virtual Display / Virtual Desktop Monitor) "
        "or explicitly allow a physical output."
    )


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
    parser.add_argument("--probe-parsec-vdd", action="store_true", help="Read-only check for Parsec Virtual Display Adapter availability")
    parser.add_argument("--dry-run", action="store_true", help="Validate parameters and print JSON capture plan")
    args = parser.parse_args(argv)

    if args.probe_parsec_vdd:
        print(json.dumps(probe_parsec_vdd()))
        return 0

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
