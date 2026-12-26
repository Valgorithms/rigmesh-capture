<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Video\Pipeline\FfmpegPipelineBuilder;

/**
 * Shell-free array-form ffmpeg command builders for nearest-neighbor cropping/scaling,
 * slow-mo time remapping, reel concatenation, contact sheets, and QA probing.
 */
final class FfmpegCommandBuilder
{
    /**
     * @param array{x: int, y: int, width: int, height: int, scale: int, out_width: int, out_height: int}|null $cropRect
     */
    public static function nearestScaleFilter(CaptureSpec $spec, ?array $cropRect = null): string
    {
        $scale = "scale={$spec->outputWidth}:{$spec->outputHeight}:flags=neighbor";
        if ($cropRect === null) {
            return $scale;
        }

        return sprintf(
            'crop=%d:%d:%d:%d,%s',
            $cropRect['width'],
            $cropRect['height'],
            $cropRect['x'],
            $cropRect['y'],
            $scale,
        );
    }

    /**
     * @return list<string>
     */
    public static function buildTimeRemapCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPath,
        float $speedFactor,
        int $targetFps = 25,
        string $codec = 'libx264',
    ): array {
        if (!is_finite($speedFactor) || $speedFactor <= 0.0 || $speedFactor > 16.0) {
            throw new InvalidArgumentException('speedFactor must be between 0 (exclusive) and 16.');
        }
        if ($targetFps < 1 || $targetFps > 120) {
            throw new InvalidArgumentException('targetFps must be between 1 and 120.');
        }
        if (!in_array($codec, CaptureSpec::CODECS, true)) {
            throw new InvalidArgumentException("Unsupported codec: '{$codec}'.");
        }

        $ptsExpr = sprintf('setpts=PTS/%.6F', $speedFactor);

        return array_values([
            $ffmpegBin,
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-i', $inputPath,
            '-vf', $ptsExpr,
            '-r', (string) $targetFps,
            '-an',
            ...self::codecArgs($codec),
            $outputPath,
        ]);
    }

    /**
     * @return list<string>
     */
    public static function buildConcatReelCommand(
        string $ffmpegBin,
        string $concatListFile,
        string $outputPath,
        ?string $audioTrackPath = null,
        ?float $audioOffsetSeconds = null,
        string $codec = 'libx264',
    ): array {
        if (!in_array($codec, CaptureSpec::CODECS, true)) {
            throw new InvalidArgumentException("Unsupported codec: '{$codec}'.");
        }

        $cmd = [
            $ffmpegBin,
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-f', 'concat',
            '-safe', '0',
            '-i', $concatListFile,
        ];

        if ($audioTrackPath !== null && $audioTrackPath !== '') {
            if ($audioOffsetSeconds !== null && $audioOffsetSeconds > 0.0) {
                $cmd[] = '-ss';
                $cmd[] = sprintf('%.3f', $audioOffsetSeconds);
            }
            $cmd[] = '-i';
            $cmd[] = $audioTrackPath;
            $cmd[] = '-map';
            $cmd[] = '0:v:0';
            $cmd[] = '-map';
            $cmd[] = '1:a:0';
            $cmd[] = '-shortest';
            $cmd[] = '-c:a';
            $cmd[] = 'aac';
            $cmd[] = '-b:a';
            $cmd[] = '192k';
        } else {
            $cmd[] = '-an';
        }

        array_push($cmd, ...self::codecArgs($codec));
        $cmd[] = $outputPath;

        return array_values($cmd);
    }

    /**
     * @return list<string>
     */
    public static function buildContactSheetCommand(
        string $ffmpegBin,
        string $inputPath,
        string $outputPath,
        int $columns = 4,
        int $rows = 3,
        int $tileWidth = 480,
        float $intervalSeconds = 1.0,
    ): array {
        return FfmpegPipelineBuilder::buildContactSheetCommand(
            $ffmpegBin,
            $inputPath,
            $outputPath,
            $columns,
            $rows,
            $tileWidth,
            $intervalSeconds,
        );
    }

    /**
     * Uses only ffmpeg (no ffprobe dependency) to hash every decoded frame.
     *
     * @return list<string>
     */
    public static function buildFrameMd5Command(string $ffmpegBin, string $inputPath): array
    {
        return FfmpegPipelineBuilder::buildFrameMd5Command($ffmpegBin, $inputPath);
    }

    /**
     * Uses only ffmpeg signalstats filter to emit per-frame mean luma (YAVG).
     *
     * @return list<string>
     */
    public static function buildLumaProbeCommand(string $ffmpegBin, string $inputPath): array
    {
        return FfmpegPipelineBuilder::buildLumaProbeCommand($ffmpegBin, $inputPath);
    }

    /**
     * Single-pass quality probe emitting per-frame MD5 digests on stdout (`framemd5`)
     * and per-frame mean luma (`lavfi.signalstats.YAVG`) on stderr without temporary files.
     *
     * @return list<string>
     */
    public static function buildCombinedQualityProbeCommand(string $ffmpegBin, string $inputPath): array
    {
        if (trim($ffmpegBin) === '' || str_contains($ffmpegBin, "\0")) {
            throw new InvalidArgumentException('ffmpegBin must be a non-empty string without NUL bytes.');
        }
        if (trim($inputPath) === '' || str_contains($inputPath, "\0")) {
            throw new InvalidArgumentException('inputPath must be a non-empty string without NUL bytes.');
        }

        return [
            $ffmpegBin, '-hide_banner', '-loglevel', 'info',
            '-i', $inputPath,
            '-map', '0:v:0',
            '-vf', 'signalstats,metadata=mode=print:key=lavfi.signalstats.YAVG',
            '-f', 'framemd5',
            '-',
        ];
    }

    /**
     * Build a Windows DXGI Desktop Duplication (`ddagrab`) capture command targeting a
     * virtual monitor region (eliminating PrintWindow GDI readback stalls).
     *
     * @return list<string>
     */
    public static function buildDdagrabCaptureCommand(
        string $ffmpegBin,
        string $outputPath,
        int $outputIdx,
        int $offsetX,
        int $offsetY,
        int $width,
        int $height,
        int $fps = 25,
        ?float $durationSeconds = null,
        ?int $scaleWidth = null,
        ?int $scaleHeight = null,
        string $codec = 'libx264',
        bool $drawMouse = false,
    ): array {
        if (trim($ffmpegBin) === '' || str_contains($ffmpegBin, "\0")) {
            throw new InvalidArgumentException('ffmpegBin must be a non-empty string without NUL bytes.');
        }
        if (trim($outputPath) === '' || str_contains($outputPath, "\0")) {
            throw new InvalidArgumentException('outputPath must be a non-empty string without NUL bytes.');
        }
        if ($outputIdx < 0 || $offsetX < 0 || $offsetY < 0) {
            throw new InvalidArgumentException('outputIdx, offsetX, and offsetY must be non-negative.');
        }
        if ($width < 64 || $height < 64 || ($width % 2) !== 0 || ($height % 2) !== 0) {
            throw new InvalidArgumentException('width and height must be even integers >= 64.');
        }
        if ($fps < 1 || $fps > 120) {
            throw new InvalidArgumentException('fps must be between 1 and 120.');
        }
        if ($durationSeconds !== null && (!is_finite($durationSeconds) || $durationSeconds <= 0.0)) {
            throw new InvalidArgumentException('durationSeconds must be positive when provided.');
        }
        if (!in_array($codec, CaptureSpec::CODECS, true)) {
            throw new InvalidArgumentException("Unsupported codec: '{$codec}'.");
        }

        $filter = sprintf(
            'ddagrab=output_idx=%d:framerate=%d:offset_x=%d:offset_y=%d:video_size=%dx%d:draw_mouse=%d,hwdownload,format=bgra',
            $outputIdx,
            $fps,
            $offsetX,
            $offsetY,
            $width,
            $height,
            $drawMouse ? 1 : 0,
        );
        if ($scaleWidth !== null && $scaleHeight !== null) {
            if ($scaleWidth < 64 || $scaleHeight < 64) {
                throw new InvalidArgumentException('scaleWidth and scaleHeight must be >= 64.');
            }
            $filter .= sprintf(',scale=%d:%d:flags=neighbor', $scaleWidth, $scaleHeight);
        }

        $cmd = [
            $ffmpegBin,
            '-y',
            '-hide_banner',
            '-loglevel', 'error',
            '-filter_complex', $filter,
        ];
        if ($durationSeconds !== null) {
            $targetFrames = max(1, (int) round($durationSeconds * $fps));
            $cmd[] = '-frames:v';
            $cmd[] = (string) $targetFrames;
            $cmd[] = '-r';
            $cmd[] = (string) $fps;
        }
        $cmd[] = '-an';
        array_push($cmd, ...self::codecArgs($codec));
        $cmd[] = $outputPath;

        return array_values($cmd);
    }

    /**
     * @return list<string>
     */
    private static function codecArgs(string $codec): array
    {
        return match ($codec) {
            'ffv1' => ['-c:v', 'ffv1', '-level', '3', '-pix_fmt', 'yuv420p'],
            'h264_nvenc' => ['-c:v', 'h264_nvenc', '-preset', 'p4', '-cq', '19', '-pix_fmt', 'yuv420p'],
            default => ['-c:v', 'libx264', '-preset', 'medium', '-crf', '18', '-pix_fmt', 'yuv420p', '-movflags', '+faststart'],
        };
    }
}
