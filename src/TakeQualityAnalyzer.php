<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use InvalidArgumentException;
use RuntimeException;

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
        $hashes = [];
        $lines = preg_split('/\r?\n/', $stdout) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $parts = explode(',', $trimmed);
            if (count($parts) >= 6) {
                $hashes[] = trim($parts[5]);
            }
        }

        return $hashes;
    }

    /**
     * Parse ffmpeg `signalstats,metadata=mode=print:file=-` output into ordered YAVG luma values (CRLF-safe).
     *
     * @return list<float>
     */
    public static function parseSignalstatsYavg(string $output): array
    {
        $values = [];
        if (preg_match_all('/^lavfi\.signalstats\.YAVG=([0-9]+(?:\.[0-9]+)?)\r?$/m', $output, $matches) > 0) {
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
        if ($captureFps <= 0.0 || $slowMoFactor <= 0.0) {
            throw new InvalidArgumentException('captureFps and slowMoFactor must be positive.');
        }

        $total = count($frameHashes);
        if ($total === 0) {
            return [
                'total_frames' => 0,
                'unique_frames' => 0,
                'effective_unique_fps' => 0.0,
                'max_hold_frames' => 0,
                'failures' => ['No decoded frames present in take.'],
            ];
        }

        $unique = 1;
        $hold = 0;
        $maxHold = 0;
        $prev = $frameHashes[0];

        for ($i = 1; $i < $total; $i++) {
            $curr = $frameHashes[$i];
            if ($curr === $prev) {
                $hold++;
                if ($hold > $maxHold) {
                    $maxHold = $hold;
                }
            } else {
                $unique++;
                $hold = 0;
                $prev = $curr;
            }
        }

        $durationSeconds = $total / $captureFps;
        $effectiveDuration = $durationSeconds * $slowMoFactor;
        $effectiveUniqueFps = $effectiveDuration > 0.0 ? ($unique / $effectiveDuration) : 0.0;

        $failures = [];
        if ($effectiveUniqueFps < $minUniqueFps) {
            $failures[] = sprintf(
                'Effective unique FPS %.2f is below minimum %.2f.',
                $effectiveUniqueFps,
                $minUniqueFps,
            );
        }
        if ($maxHold > $maxHoldFrames) {
            $failures[] = sprintf(
                'Max duplicate-frame hold %d exceeds limit %d.',
                $maxHold,
                $maxHoldFrames,
            );
        }

        return [
            'total_frames' => $total,
            'unique_frames' => $unique,
            'effective_unique_fps' => $effectiveUniqueFps,
            'max_hold_frames' => $maxHold,
            'failures' => $failures,
        ];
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
        if ($playbackFps <= 0.0) {
            throw new InvalidArgumentException('playbackFps must be positive.');
        }

        $n = count($lumaSeries);
        if ($n < 3) {
            return ['peak_flashes_per_second' => 0.0, 'violations' => 0, 'failures' => []];
        }

        // Record indices where luminance reverses direction with magnitude >= threshold.
        $transitionTimes = [];
        $lastDir = 0;
        $anchor = $lumaSeries[0];

        for ($i = 1; $i < $n; $i++) {
            $delta = $lumaSeries[$i] - $anchor;
            if ($delta >= $lumaDeltaThreshold) {
                if ($lastDir !== 1) {
                    $transitionTimes[] = $i / $playbackFps;
                    $lastDir = 1;
                }
                $anchor = $lumaSeries[$i];
            } elseif ($delta <= -$lumaDeltaThreshold) {
                if ($lastDir !== -1) {
                    $transitionTimes[] = $i / $playbackFps;
                    $lastDir = -1;
                }
                $anchor = $lumaSeries[$i];
            }
        }

        // Two opposing transitions equal one complete flash cycle.
        $peak = 0.0;
        $violations = 0;
        $tCount = count($transitionTimes);
        $left = 0;

        for ($right = 0; $right < $tCount; $right++) {
            while (($transitionTimes[$right] - $transitionTimes[$left]) > 1.0) {
                $left++;
            }
            $transitionsInWindow = $right - $left + 1;
            $flashesInWindow = $transitionsInWindow / 2.0;
            if ($flashesInWindow > $peak) {
                $peak = $flashesInWindow;
            }
            if ($flashesInWindow > $maxFlashesPerSecond) {
                $violations++;
            }
        }

        $failures = [];
        if ($violations > 0) {
            $failures[] = sprintf(
                'Peak flash rate %.2f flashes/s exceeds safe limit %.2f flashes/s (%d violating window(s)).',
                $peak,
                $maxFlashesPerSecond,
                $violations,
            );
        }

        return [
            'peak_flashes_per_second' => $peak,
            'violations' => $violations,
            'failures' => $failures,
        ];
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

        $md5Out = self::runCommandCapture(FfmpegCommandBuilder::buildFrameMd5Command($ffmpegBin, $clipPath));
        $lumaOut = self::runCommandCapture(FfmpegCommandBuilder::buildLumaProbeCommand($ffmpegBin, $clipPath));

        return self::evaluate(
            frameHashes: self::parseFramemd5($md5Out),
            lumaSeries: self::parseSignalstatsYavg($lumaOut),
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
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-cap-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException('Unable to create temporary capture QA directory.');
        }
        $stdoutFile = $tmpDir . DIRECTORY_SEPARATOR . 'out.txt';
        $stderrFile = $tmpDir . DIRECTORY_SEPARATOR . 'err.txt';

        try {
            $pipes = [];
            $proc = @proc_open(
                $argv,
                [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutFile, 'wb'],
                    2 => ['file', $stderrFile, 'wb'],
                ],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (!is_resource($proc)) {
                throw new RuntimeException('Failed to execute command: ' . basename($argv[0]));
            }
            if (isset($pipes[0]) && is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            $exit = proc_close($proc);
            $stdout = is_file($stdoutFile) ? (string) file_get_contents($stdoutFile) : '';
            $stderr = is_file($stderrFile) ? (string) file_get_contents($stderrFile) : '';
            if ($exit !== 0) {
                throw new RuntimeException("Command failed (exit {$exit}): " . trim($stderr));
            }

            return $stdout;
        } finally {
            @unlink($stdoutFile);
            @unlink($stderrFile);
            @rmdir($tmpDir);
        }
    }
}
