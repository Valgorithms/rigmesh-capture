<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Capture\CaptureSpec;
use Valgorithms\Rigmesh\Capture\FfmpegCommandBuilder;

final class CaptureSpecAndFfmpegTest extends TestCase
{
    public function testDefaultsToOffscreenAndComputesCenteredIntegerCrop(): void
    {
        $spec = new CaptureSpec(scale: 4, outputWidth: 1920, outputHeight: 1080, fps: 25);
        self::assertSame('offscreen', $spec->windowMode);

        // 31x17 tiles @ 32px = 992x544 source pane; scale 4 => 480x270 centered crop.
        $crop = $spec->computeCropRect(992, 544);
        self::assertSame([
            'x' => 256,
            'y' => 137,
            'width' => 480,
            'height' => 270,
            'scale' => 4,
            'out_width' => 1920,
            'out_height' => 1080,
        ], $crop);

        $filter = FfmpegCommandBuilder::nearestScaleFilter($spec, $crop);
        self::assertSame('crop=480:270:256:137,scale=1920:1080:flags=neighbor', $filter);
    }

    public function testRoundTripFromArrayAndRejectsInvalidValues(): void
    {
        $spec = new CaptureSpec(scale: 3, fps: 50, slowMoFactor: 0.5, windowMode: 'visible', backend: 'wgc', codec: 'ffv1');
        $rebuilt = CaptureSpec::fromArray($spec->toArray());
        self::assertSame($spec->toArray(), $rebuilt->toArray());
        self::assertSame(2.0, $spec->speedUpFactor());
        self::assertSame(100.0, $spec->effectivePlaybackFps());

        $this->expectException(InvalidArgumentException::class);
        new CaptureSpec(scale: 9);
    }

    public function testFfmpegCommandBuildersAreArrayForm(): void
    {
        $remap = FfmpegCommandBuilder::buildTimeRemapCommand('ffmpeg', 'in.mp4', 'out.mp4', 2.0, 25);
        self::assertSame('ffmpeg', $remap[0]);
        self::assertContains('setpts=PTS/2.000000', $remap);
        self::assertContains('-r', $remap);
        self::assertContains('25', $remap);

        $concat = FfmpegCommandBuilder::buildConcatReelCommand('ffmpeg', 'list.txt', 'reel.mp4', 'track.mp3', 1.5);
        self::assertContains('-f', $concat);
        self::assertContains('concat', $concat);
        self::assertContains('track.mp3', $concat);
        self::assertContains('1.500', $concat);

        $sheet = FfmpegCommandBuilder::buildContactSheetCommand('ffmpeg', 'in.mp4', 'sheet.jpg', 4, 3, 480, 0.5);
        self::assertContains('fps=1/0.5000,scale=480:-1:flags=neighbor,tile=4x3', $sheet);

        $md5 = FfmpegCommandBuilder::buildFrameMd5Command('ffmpeg', 'in.mp4');
        self::assertContains('framemd5', $md5);

        $luma = FfmpegCommandBuilder::buildLumaProbeCommand('ffmpeg', 'in.mp4');
        self::assertContains('signalstats,metadata=mode=print:file=-', $luma);

        $combined = FfmpegCommandBuilder::buildCombinedQualityProbeCommand('ffmpeg', 'in.mp4');
        self::assertContains('info', $combined);
        self::assertContains('signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG', $combined);
        self::assertContains('framemd5', $combined);

        $bitbltSpec = new CaptureSpec(backend: 'bitblt');
        self::assertSame('bitblt', $bitbltSpec->backend);

        $dda = FfmpegCommandBuilder::buildDdagrabCaptureCommand(
            ffmpegBin: 'ffmpeg',
            outputPath: 'take.mp4',
            outputIdx: 2,
            offsetX: 16,
            offsetY: 40,
            width: 640,
            height: 360,
            fps: 30,
            durationSeconds: 6.5,
            scaleWidth: 1920,
            scaleHeight: 1080,
            codec: 'h264_nvenc',
        );
        self::assertContains('ddagrab=output_idx=2:framerate=30:offset_x=16:offset_y=40:video_size=640x360:draw_mouse=0,hwdownload,format=bgra,scale=1920:1080:flags=neighbor', $dda);
        self::assertContains('-frames:v', $dda);
        self::assertContains('195', $dda);
        self::assertContains('h264_nvenc', $dda);
    }

    public function testPythonCaptureHostDefaultsOffscreenAwayFromWgcOnWindows(): void
    {
        $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'python' . DIRECTORY_SEPARATOR . 'rigmesh_capture_host.py';
        self::assertFileExists($script);

        $python = \Valgorithms\Rigmesh\Video\Analysis\OpticalVibrationAnalyzer::defaultPythonCommand();
        $code = <<<'PY'
import importlib.util, json, sys
spec = importlib.util.spec_from_file_location("rch", sys.argv[1])
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)
print(json.dumps({
    "nt_offscreen": mod.build_plan(mode="offscreen", backend="auto", platform_name="nt")["backend"],
    "nt_hidden": mod.build_plan(mode="hidden", backend="auto", platform_name="nt")["backend"],
    "nt_visible": mod.build_plan(mode="visible", backend="auto", platform_name="nt")["backend"],
    "nt_bitblt": mod.build_plan(mode="offscreen", backend="bitblt", platform_name="nt")["backend"],
    "posix_offscreen": mod.build_plan(mode="offscreen", backend="auto", platform_name="posix")["backend"],
}))
PY;
        $out = \Valgorithms\Rigmesh\Capture\TakeQualityAnalyzer::runCommandCapture([...$python, '-c', $code, $script]);
        $decoded = json_decode(trim($out), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('printwindow', $decoded['nt_offscreen']);
        self::assertSame('printwindow', $decoded['nt_hidden']);
        self::assertSame('wgc', $decoded['nt_visible']);
        self::assertSame('bitblt', $decoded['nt_bitblt']);
        self::assertSame('xvfb', $decoded['posix_offscreen']);
    }
}
