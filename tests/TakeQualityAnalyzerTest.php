<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Capture\TakeQualityAnalyzer;

final class TakeQualityAnalyzerTest extends TestCase
{
    public function testParsesCrlfFramemd5AndSignalstats(): void
    {
        $md5 = "#format: frame checksums\r\n0, 0, 0, 1, 100, aaa111\r\n0, 1, 1, 1, 100, bbb222\r\n";
        self::assertSame(['aaa111', 'bbb222'], TakeQualityAnalyzer::parseFramemd5($md5));

        $stats = "frame:0 pts:0\r\nlavfi.signalstats.YAVG=42.5\r\nframe:1 pts:1\r\n[Parsed_metadata_1 @ 0x1] lavfi.signalstats.YAVG=190.25\r\n";
        self::assertSame([42.5, 190.25], TakeQualityAnalyzer::parseSignalstatsYavg($stats));
    }

    public function testDetectsLowUniqueFpsAndExcessiveHold(): void
    {
        $good = [];
        for ($i = 0; $i < 50; $i++) {
            $good[] = "h{$i}";
        }
        $reportGood = TakeQualityAnalyzer::evaluate($good, array_fill(0, 50, 100.0), captureFps: 25.0);
        self::assertTrue($reportGood->passed);
        self::assertSame(25.0, $reportGood->effectiveUniqueFps);
        self::assertSame(0, $reportGood->maxHoldFrames);

        $stutter = ['a', 'a', 'a', 'a', 'b', 'b', 'b', 'b', 'c', 'c', 'c', 'c'];
        $reportBad = TakeQualityAnalyzer::evaluate($stutter, array_fill(0, 12, 100.0), captureFps: 25.0, minUniqueFps: 22.0, maxHoldFrames: 2);
        self::assertFalse($reportBad->passed);
        self::assertSame(3, $reportBad->maxHoldFrames);
        self::assertCount(2, $reportBad->failures);
    }

    public function testFlashRateEvaluatedAtFinalPlaybackSpeed(): void
    {
        // Alternate dark/bright every 2 frames => 12 opposing reversals/sec at 25fps (~6 flashes/s).
        $luma = [];
        for ($i = 0; $i < 50; $i++) {
            $luma[] = (($i >> 1) % 2 === 0) ? 20.0 : 220.0;
        }
        $hashes = array_map(static fn (int $i): string => "f{$i}", range(0, 49));

        // At normal speed (1.0x), this violates 3 flashes/s!
        $unsafe = TakeQualityAnalyzer::evaluate($hashes, $luma, captureFps: 25.0, slowMoFactor: 1.0, maxFlashesPerSecond: 3.0);
        self::assertFalse($unsafe->passed);
        self::assertGreaterThan(3.0, $unsafe->peakFlashesPerSecond);
        self::assertGreaterThan(0, $unsafe->flashViolations);

        // If filmed 2x fast (slowMoFactor = 0.5 -> playbackFps = 50 -> actually faster), still violates.
        // If stretched 3x slower (slowMoFactor = 3.0 -> playbackFps = 8.33), flash rate drops below 3/s.
        $slower = TakeQualityAnalyzer::evaluate(
            $hashes,
            $luma,
            captureFps: 25.0,
            slowMoFactor: 3.0,
            minUniqueFps: 5.0,
            maxFlashesPerSecond: 3.0,
        );
        self::assertLessThanOrEqual(3.0, $slower->peakFlashesPerSecond);
        self::assertSame(0, $slower->flashViolations);
    }

    public function testLiveFfmpegSyntheticClipInspection(): void
    {
        $ffmpeg = self::findFfmpeg();
        if ($ffmpeg === null) {
            self::markTestSkipped('ffmpeg unavailable on PATH.');
        }

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-cap-live-' . bin2hex(random_bytes(5));
        mkdir($tmpDir, 0700, true);
        $clip = $tmpDir . DIRECTORY_SEPARATOR . 'synthetic.mp4';
        try {
            TakeQualityAnalyzer::runCommandCapture([
                $ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'testsrc=duration=1:size=320x180:rate=25',
                '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
                $clip,
            ]);
            $report = TakeQualityAnalyzer::inspectClipWithFfmpeg($clip, captureFps: 25.0, ffmpegBin: $ffmpeg);
            self::assertTrue($report->passed, implode('; ', $report->failures));
            self::assertGreaterThanOrEqual(24, $report->totalFrames);
            self::assertSame('measured', $report->provenance);
        } finally {
            @unlink($clip);
            @rmdir($tmpDir);
        }
    }

    private static function findFfmpeg(): ?string
    {
        $names = PHP_OS_FAMILY === 'Windows' ? ['ffmpeg.exe', 'ffmpeg'] : ['ffmpeg'];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            $dir = trim($dir);
            if ($dir === '') {
                continue;
            }
            foreach ($names as $name) {
                $full = $dir . DIRECTORY_SEPARATOR . $name;
                if (is_file($full)) {
                    return $full;
                }
            }
        }

        return null;
    }
}
