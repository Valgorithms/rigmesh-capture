import json
import subprocess
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import rigmesh_capture_host as host


class RigmeshCaptureHostTest(unittest.TestCase):
    def test_crop_and_offscreen_origin(self) -> None:
        crop = host.compute_crop_rect(992, 544, 4, 1920, 1080)
        self.assertEqual(crop, {
            "x": 256,
            "y": 137,
            "width": 480,
            "height": 270,
            "scale": 4,
            "out_width": 1920,
            "out_height": 1080,
        })
        self.assertEqual(host.compute_offscreen_origin(1920, 0), (2048, 0))

    def test_plan_flags_hidden_desktop_gpu_limitation(self) -> None:
        off = host.build_plan(mode="offscreen")
        hid = host.build_plan(mode="hidden")
        self.assertTrue(off["preserves_gpu_plane_masters"])
        self.assertFalse(hid["preserves_gpu_plane_masters"])

    def test_windows_auto_backend_avoids_wgc_for_offscreen(self) -> None:
        self.assertEqual(host.build_plan(mode="offscreen", backend="auto", platform_name="nt")["backend"], "printwindow")
        self.assertEqual(host.build_plan(mode="hidden", backend="auto", platform_name="nt")["backend"], "printwindow")
        self.assertEqual(host.build_plan(mode="visible", backend="auto", platform_name="nt")["backend"], "wgc")
        self.assertEqual(host.build_plan(mode="offscreen", backend="bitblt", platform_name="nt")["backend"], "bitblt")
        self.assertEqual(host.build_plan(mode="offscreen", backend="auto", platform_name="posix")["backend"], "xvfb")

    def test_virtual_monitor_auto_selects_ddagrab_and_refuses_physical_only(self) -> None:
        self.assertTrue(host.is_virtual_adapter_name("Parsec Virtual Display Adapter"))
        self.assertTrue(host.is_virtual_adapter_name("Virtual Desktop Monitor"))
        self.assertTrue(host.is_virtual_adapter_name("Meta Virtual Monitor"))
        self.assertTrue(host.is_virtual_adapter_name("IddSampleDriver"))
        self.assertFalse(host.is_virtual_adapter_name("NVIDIA GeForce RTX 3080 Ti"))

        displays = {
            "attached_monitors": [
                {"output_idx": 0, "device": r"\\.\DISPLAY1", "adapter": "NVIDIA GeForce RTX 3080 Ti", "left": 0, "top": 0, "width": 1920, "height": 1080, "is_primary": True, "is_virtual": False},
                {"output_idx": 1, "device": r"\\.\DISPLAY16", "adapter": "Parsec Virtual Display Adapter", "left": 1920, "top": 0, "width": 1920, "height": 1080, "is_primary": False, "is_virtual": True},
            ],
        }
        self.assertIsNone(host.select_virtual_monitor(displays, requested_idx=0, allow_physical=False))
        vmon = host.select_virtual_monitor(displays)
        self.assertIsNotNone(vmon)
        assert vmon is not None
        self.assertEqual(vmon["output_idx"], 1)

        plan = host.build_plan(mode="offscreen", backend="auto", platform_name="nt", virtual_monitor=vmon, fps=30)
        self.assertEqual(plan["backend"], "ddagrab")
        self.assertEqual(plan["window_origin"], {"x": 1920, "y": 0})
        self.assertEqual(plan["ddagrab_output_idx"], 1)
        self.assertIn("ddagrab=output_idx=1:framerate=30", plan["ddagrab_filter"])
        self.assertIn("scale=1920:1080:flags=neighbor", plan["ddagrab_filter"])

    def test_parsec_remove_payload_encoding(self) -> None:
        self.assertEqual(host.encode_parsec_remove_payload(0), b"\x00" * 32)
        self.assertEqual(host.encode_parsec_remove_payload(1), b"\x00\x01" + b"\x00" * 30)
        self.assertEqual(host.encode_parsec_remove_payload(0x0102), b"\x01\x02" + b"\x00" * 30)
        with self.assertRaises(ValueError):
            host.encode_parsec_remove_payload(-1)
        with self.assertRaises(ValueError):
            host.encode_parsec_remove_payload(0x10000)

    def test_ensure_virtual_monitor_reuses_attached_or_auto_attaches_parsec(self) -> None:
        attached = {
            "attached_monitors": [
                {"output_idx": 0, "device": r"\\.\DISPLAY1", "adapter": "Primary GPU", "left": 0, "top": 0, "width": 1920, "height": 1080, "is_primary": True, "is_virtual": False},
                {"output_idx": 1, "device": r"\\.\DISPLAY16", "adapter": "Parsec Virtual Display Adapter", "left": 1920, "top": 0, "width": 1920, "height": 1080, "is_primary": False, "is_virtual": True},
            ],
            "installed_virtual_adapters": ["Parsec Virtual Display Adapter"],
        }
        factory_calls: list[float] = []

        class _FakeVdd:
            closed = False

            def __init__(self, timeout_s: float = 5.0) -> None:
                factory_calls.append(timeout_s)
                self.monitor = {
                    "output_idx": 2,
                    "device": r"\\.\DISPLAY16",
                    "adapter": "Parsec Virtual Display Adapter",
                    "left": 1920,
                    "top": 0,
                    "width": 1920,
                    "height": 1080,
                    "is_primary": False,
                    "is_virtual": True,
                }

            def __enter__(self) -> "_FakeVdd":
                return self

            def __exit__(self, exc_type, exc, tb) -> None:
                _FakeVdd.closed = True

        # Existing virtual monitor is reused without invoking Parsec auto-attach.
        with host.ensure_virtual_monitor(
            detect_fn=lambda: attached,
            parsec_path_fn=lambda: r"\\?\fake-parsec",
            parsec_factory=_FakeVdd,
        ) as mon:
            self.assertEqual(mon["output_idx"], 1)
        self.assertEqual(factory_calls, [])

        # When only physical monitors are attached, Parsec VDD attaches temporarily and cleans up on error.
        physical_only = {
            "attached_monitors": [attached["attached_monitors"][0]],
            "installed_virtual_adapters": ["Parsec Virtual Display Adapter"],
        }
        _FakeVdd.closed = False
        with self.assertRaises(RuntimeError):
            with host.ensure_virtual_monitor(
                detect_fn=lambda: physical_only,
                parsec_path_fn=lambda: r"\\?\fake-parsec",
                parsec_factory=_FakeVdd,
            ) as mon:
                self.assertEqual(mon["output_idx"], 2)
                raise RuntimeError("boom")
        self.assertEqual(len(factory_calls), 1)
        self.assertTrue(_FakeVdd.closed)

        # When auto-attach is disabled and no virtual monitor is attached, raises cleanly.
        with self.assertRaises(RuntimeError):
            with host.ensure_virtual_monitor(
                detect_fn=lambda: physical_only,
                parsec_path_fn=lambda: r"\\?\fake-parsec",
                auto_attach_parsec=False,
            ):
                pass

    def test_cli_dry_run_outputs_valid_json(self) -> None:
        proc = subprocess.run(
            [sys.executable, str(Path(__file__).resolve().parent / "rigmesh_capture_host.py"), "--mode", "offscreen", "--scale", "4", "--dry-run"],
            check=True,
            capture_output=True,
            text=True,
        )
        data = json.loads(proc.stdout)
        self.assertEqual(data["schema"], host.SCHEMA)
        self.assertEqual(data["crop"]["width"], 480)


if __name__ == "__main__":
    unittest.main()
