<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use InvalidArgumentException;

/**
 * Deterministic BPM/bar timing grid for music-synced filming and slow-mo capture.
 */
final readonly class BeatGrid
{
    public function __construct(
        public float $bpm,
        public int $beatsPerBar = 4,
        public float $offsetSeconds = 0.0,
    ) {
        if (!is_finite($this->bpm) || $this->bpm <= 0.0 || $this->bpm > 400.0) {
            throw new InvalidArgumentException('bpm must be between 0 (exclusive) and 400.');
        }
        if ($this->beatsPerBar < 1 || $this->beatsPerBar > 16) {
            throw new InvalidArgumentException('beatsPerBar must be between 1 and 16.');
        }
        if (!is_finite($this->offsetSeconds) || $this->offsetSeconds < 0.0) {
            throw new InvalidArgumentException('offsetSeconds must be non-negative.');
        }
    }

    public function beatDurationSeconds(): float
    {
        return 60.0 / $this->bpm;
    }

    public function barDurationSeconds(float $bars = 1.0): float
    {
        return $this->beatDurationSeconds() * $this->beatsPerBar * $bars;
    }

    public function barStartSeconds(float $barIndex): float
    {
        return $this->offsetSeconds + $this->barDurationSeconds($barIndex);
    }

    /**
     * How many wall-clock seconds to record when capturing in slow motion.
     * Example: 4.0 s final shot with slowMoFactor=0.5 requires 8.0 s of recording.
     */
    public function captureDurationSeconds(float $finalSeconds, float $slowMoFactor = 1.0): float
    {
        if ($finalSeconds <= 0.0 || $slowMoFactor <= 0.0) {
            throw new InvalidArgumentException('finalSeconds and slowMoFactor must be positive.');
        }

        return $finalSeconds / $slowMoFactor;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'bpm' => $this->bpm,
            'beats_per_bar' => $this->beatsPerBar,
            'offset_seconds' => $this->offsetSeconds,
            'bar_duration_seconds' => round($this->barDurationSeconds(1.0), 4),
        ];
    }
}
