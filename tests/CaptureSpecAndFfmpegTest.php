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
    }
}
