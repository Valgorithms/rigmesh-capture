<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use RuntimeException;
use Valgorithms\Rigmesh\Video\Analysis\FrameQualityAnalyzer;
use Valgorithms\Rigmesh\Video\Process\ProcessCapture;

/**
 * Automated post-take QA gate enforcing:
 *   1. Unique-frame FPS (default >= 22.0 fps)
 *   2. Max duplicate-frame hold (default <= 2 consecutive repeated frames)
 *   3. Photosensitive flash rate (default <= 3.0 flashes/sec at final playback speed)
 */
final class TakeQualityAnalyzer
{
    /**
     * Parse ffmpeg `-f framemd5 -` stdout lines into ordered per-frame MD5 digests (CRLF-safe).
     *
     * @return list<string>
     */
    public static function parseFramemd5(string $stdout): array
    {
        return FrameQualityAnalyzer::parseFramemd5($stdout);
    }

    /**
     * Parse ffmpeg `signalstats,metadata=mode=print` output (stdout `file=-` or stderr log lines)
     * into ordered YAVG luma values (CRLF-safe).
     *
     * @return list<float>
     */
    public static function parseSignalstatsYavg(string $output): array
    {
        $values = [];
        if (preg_match_all('/(?:^|\s)lavfi\.signalstats\.YAVG=([0-9]+(?:\.[0-9]+)?)\r?$/m', $output, $matches) > 0) {
            foreach ($matches[1] as $raw) {
                $values[] = (float) $raw;
            }
        }

        return $values;
    }

    /**
     * Analyze frame hashes for unique-frame FPS and consecutive duplicate-frame holds.
     *
     * @param list<string> $frameHashes
     * @return array{total_frames: int, unique_frames: int, effective_unique_fps: float, max_hold_frames: int, failures: list<string>}
     */
    public static function analyzeFrames(
        array $frameHashes,
        float $captureFps,
        float $slowMoFactor = 1.0,
        float $minUniqueFps = 22.0,
        int $maxHoldFrames = 2,
    ): array {
        $result = FrameQualityAnalyzer::evaluateFrames($frameHashes, $captureFps, $slowMoFactor, $minUniqueFps, $maxHoldFrames);
        if ($result['total_frames'] === 0 && $result['failures'] === ['No decoded frames present in media.']) {
            $result['failures'] = ['No decoded frames present in take.'];
        }

        return $result;
    }

    /**
     * Count photosensitive opposing luminance transitions (flash pairs) per sliding 1-second window
     * at final film playback speed (`$playbackFps = $captureFps / $slowMoFactor`).
     *
     * @param list<float> $lumaSeries
     * @return array{peak_flashes_per_second: float, violations: int, failures: list<string>}
     */
    public static function analyzeFlashRate(
        array $lumaSeries,
        float $playbackFps,
        float $maxFlashesPerSecond = 3.0,
        float $lumaDeltaThreshold = 20.0,
    ): array {
        return FrameQualityAnalyzer::evaluateFlashRate($lumaSeries, $playbackFps, $maxFlashesPerSecond, $lumaDeltaThreshold);
    }

    /**
     * Evaluate both frame continuity and photosensitive flash rate into a TakeQualityReport.
     *
     * @param list<string> $frameHashes
     * @param list<float> $lumaSeries
     */
    public static function evaluate(
        array $frameHashes,
        array $lumaSeries,
        float $captureFps,
        float $slowMoFactor = 1.0,
        float $minUniqueFps = 22.0,
        int $maxHoldFrames = 2,
        float $maxFlashesPerSecond = 3.0,
        float $lumaDeltaThreshold = 20.0,
        string $provenance = 'measured',
    ): TakeQualityReport {
        $frameStats = self::analyzeFrames($frameHashes, $captureFps, $slowMoFactor, $minUniqueFps, $maxHoldFrames);
        $playbackFps = $captureFps / $slowMoFactor;
        $flashStats = self::analyzeFlashRate($lumaSeries, $playbackFps, $maxFlashesPerSecond, $lumaDeltaThreshold);

        $failures = [...$frameStats['failures'], ...$flashStats['failures']];

        return new TakeQualityReport(
            passed: $failures === [],
            totalFrames: $frameStats['total_frames'],
            uniqueFrames: $frameStats['unique_frames'],
            effectiveUniqueFps: $frameStats['effective_unique_fps'],
            maxHoldFrames: $frameStats['max_hold_frames'],
            peakFlashesPerSecond: $flashStats['peak_flashes_per_second'],
            flashViolations: $flashStats['violations'],
            failures: $failures,
            provenance: $provenance,
        );
    }

    /**
     * Inspect an encoded video clip on disk using ffmpeg (no ffprobe required).
     */
    public static function inspectClipWithFfmpeg(
        string $clipPath,
        float $captureFps,
        float $slowMoFactor = 1.0,
        string $ffmpegBin = 'ffmpeg',
        float $minUniqueFps = 22.0,
        int $maxHoldFrames = 2,
        float $maxFlashesPerSecond = 3.0,
        float $lumaDeltaThreshold = 20.0,
    ): TakeQualityReport {
        if (!is_file($clipPath) || is_link($clipPath)) {
            throw new RuntimeException('Clip file does not exist or is a symlink.');
        }

        $result = ProcessCapture::run(FfmpegCommandBuilder::buildCombinedQualityProbeCommand($ffmpegBin, $clipPath));
        if ($result['exit_code'] !== 0) {
            $detail = trim($result['stderr']);
            throw new RuntimeException(
                sprintf('Command %s failed (exit %d)%s', basename($ffmpegBin), $result['exit_code'], $detail !== '' ? ": {$detail}" : '.'),
            );
        }

        return self::evaluate(
            frameHashes: self::parseFramemd5($result['stdout']),
            lumaSeries: self::parseSignalstatsYavg($result['stderr'] . "\n" . $result['stdout']),
            captureFps: $captureFps,
            slowMoFactor: $slowMoFactor,
            minUniqueFps: $minUniqueFps,
            maxHoldFrames: $maxHoldFrames,
            maxFlashesPerSecond: $maxFlashesPerSecond,
            lumaDeltaThreshold: $lumaDeltaThreshold,
            provenance: 'measured',
        );
    }

    /**
     * Cross-OS temp-file stdout capture (avoids blocking anonymous pipes on Windows).
     *
     * @param list<string> $argv
     */
    public static function runCommandCapture(array $argv): string
    {
        return ProcessCapture::runOrFail($argv);
    }
}
