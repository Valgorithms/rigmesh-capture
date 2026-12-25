<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

/**
 * Structured automated QA verdict for a recorded take (`rigmesh.capture.qc.v1`).
 */
final readonly class TakeQualityReport
{
    public const string SCHEMA = 'rigmesh.capture.qc.v1';

    /**
     * @param list<string> $failures
     */
    public function __construct(
        public bool $passed,
        public int $totalFrames,
        public int $uniqueFrames,
        public float $effectiveUniqueFps,
        public int $maxHoldFrames,
        public float $peakFlashesPerSecond,
        public int $flashViolations,
        public array $failures = [],
        public string $provenance = 'measured',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'passed' => $this->passed,
            'total_frames' => $this->totalFrames,
            'unique_frames' => $this->uniqueFrames,
            'effective_unique_fps' => round($this->effectiveUniqueFps, 2),
            'max_hold_frames' => $this->maxHoldFrames,
            'peak_flashes_per_second' => round($this->peakFlashesPerSecond, 2),
            'flash_violations' => $this->flashViolations,
            'failures' => $this->failures,
            'provenance' => $this->provenance,
        ];
    }
}
