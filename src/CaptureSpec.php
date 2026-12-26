<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use InvalidArgumentException;

/**
 * Immutable capture configuration (`rigmesh.capture.spec.v1`).
 * Defaults to `offscreen` window mode so GPU plane masters, render targets, and
 * filters draw identically to a visible client without flashing on the user's screen.
 */
final readonly class CaptureSpec
{
    public const string SCHEMA = 'rigmesh.capture.spec.v1';

    /** @var list<string> */
    public const array WINDOW_MODES = ['offscreen', 'hidden', 'visible'];
    /** @var list<string> */
    public const array BACKENDS = ['auto', 'wgc', 'ddagrab', 'printwindow', 'bitblt', 'xvfb'];
    /** @var list<string> */
    public const array CODECS = ['libx264', 'h264_nvenc', 'ffv1'];

    public function __construct(
        public int $scale = 4,
        public int $outputWidth = 1920,
        public int $outputHeight = 1080,
        public int $fps = 25,
        public float $durationSeconds = 8.0,
        public float $slowMoFactor = 1.0,
        public string $windowMode = 'offscreen',
        public string $backend = 'auto',
        public string $codec = 'libx264',
    ) {
        if ($this->scale < 1 || $this->scale > 8) {
            throw new InvalidArgumentException('scale must be between 1 and 8.');
        }
        if ($this->outputWidth < 64 || $this->outputHeight < 64) {
            throw new InvalidArgumentException('output dimensions must be at least 64x64.');
        }
        if ($this->fps < 1 || $this->fps > 120) {
            throw new InvalidArgumentException('fps must be between 1 and 120.');
        }
        if (!is_finite($this->durationSeconds) || $this->durationSeconds <= 0.0) {
            throw new InvalidArgumentException('durationSeconds must be positive.');
        }
        if (!is_finite($this->slowMoFactor) || $this->slowMoFactor <= 0.0 || $this->slowMoFactor > 16.0) {
            throw new InvalidArgumentException('slowMoFactor must be between 0 (exclusive) and 16.');
        }
        if (!in_array($this->windowMode, self::WINDOW_MODES, true)) {
            throw new InvalidArgumentException("Unsupported windowMode: '{$this->windowMode}'.");
        }
        if (!in_array($this->backend, self::BACKENDS, true)) {
            throw new InvalidArgumentException("Unsupported backend: '{$this->backend}'.");
        }
        if (!in_array($this->codec, self::CODECS, true)) {
            throw new InvalidArgumentException("Unsupported codec: '{$this->codec}'.");
        }
    }

    /**
     * Compute the centered integer-scale crop rectangle inside a source pane.
     *
     * @return array{x: int, y: int, width: int, height: int, scale: int, out_width: int, out_height: int}
     */
    public function computeCropRect(int $sourceWidth, int $sourceHeight): array
    {
        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            throw new InvalidArgumentException('source dimensions must be positive.');
        }

        $targetW = max(1, (int) floor($this->outputWidth / $this->scale));
        $targetH = max(1, (int) floor($this->outputHeight / $this->scale));
        $cropW = min($sourceWidth, $targetW);
        $cropH = min($sourceHeight, $targetH);
        $x = max(0, (int) floor(($sourceWidth - $cropW) / 2));
        $y = max(0, (int) floor(($sourceHeight - $cropH) / 2));

        return [
            'x' => $x,
            'y' => $y,
            'width' => $cropW,
            'height' => $cropH,
            'scale' => $this->scale,
            'out_width' => $this->outputWidth,
            'out_height' => $this->outputHeight,
        ];
    }

    /**
     * Playback speed factor to apply after slow-mo capture (e.g. 0.5x capture -> 2.0x speed-up).
     */
    public function speedUpFactor(): float
    {
        return 1.0 / $this->slowMoFactor;
    }

    /**
     * Effective FPS of the capture stream once sped back up to final playback speed.
     */
    public function effectivePlaybackFps(): float
    {
        return $this->fps / $this->slowMoFactor;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            scale: isset($data['scale']) && is_int($data['scale']) ? $data['scale'] : 4,
            outputWidth: isset($data['output_width']) && is_int($data['output_width']) ? $data['output_width'] : 1920,
            outputHeight: isset($data['output_height']) && is_int($data['output_height']) ? $data['output_height'] : 1080,
            fps: isset($data['fps']) && is_int($data['fps']) ? $data['fps'] : 25,
            durationSeconds: isset($data['duration_seconds']) && (is_float($data['duration_seconds']) || is_int($data['duration_seconds']))
                ? (float) $data['duration_seconds']
                : 8.0,
            slowMoFactor: isset($data['slow_mo_factor']) && (is_float($data['slow_mo_factor']) || is_int($data['slow_mo_factor']))
                ? (float) $data['slow_mo_factor']
                : 1.0,
            windowMode: isset($data['window_mode']) && is_string($data['window_mode']) ? $data['window_mode'] : 'offscreen',
            backend: isset($data['backend']) && is_string($data['backend']) ? $data['backend'] : 'auto',
            codec: isset($data['codec']) && is_string($data['codec']) ? $data['codec'] : 'libx264',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'scale' => $this->scale,
            'output_width' => $this->outputWidth,
            'output_height' => $this->outputHeight,
            'fps' => $this->fps,
            'duration_seconds' => $this->durationSeconds,
            'slow_mo_factor' => $this->slowMoFactor,
            'window_mode' => $this->windowMode,
            'backend' => $this->backend,
            'codec' => $this->codec,
        ];
    }
}
