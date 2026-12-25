<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use InvalidArgumentException;

/**
 * Validates and compiles an ordered shot list into a deterministic beat-synced
 * reel cutlist (`rigmesh.capture.cutlist.v1`).
 */
final class CutlistPlanner
{
    public const string SCHEMA = 'rigmesh.capture.cutlist.v1';

    /**
     * @param list<array{id: string, clip_path: string, start_bar: float|int, bars: float|int, slow_mo_factor?: float|int, trim_in_seconds?: float|int}> $shots
     * @return array<string, mixed>
     */
    public static function plan(BeatGrid $grid, array $shots): array
    {
        if ($shots === []) {
            throw new InvalidArgumentException('Cutlist requires at least one shot.');
        }

        $planned = [];
        $prevEndBar = null;
        $totalFinalSeconds = 0.0;

        foreach ($shots as $shot) {
            $id = $shot['id'] ?? '';
            $clipPath = $shot['clip_path'] ?? '';
            if (!is_string($id) || trim($id) === '') {
                throw new InvalidArgumentException('Each shot requires a non-empty string id.');
            }
            if (!is_string($clipPath) || trim($clipPath) === '') {
                throw new InvalidArgumentException("Shot '{$id}' requires a clip_path.");
            }
            $startBar = (float) ($shot['start_bar'] ?? -1);
            $bars = (float) ($shot['bars'] ?? 0);
            if ($startBar < 0.0 || $bars <= 0.0) {
                throw new InvalidArgumentException("Shot '{$id}' has invalid start_bar or bars.");
            }
            if ($prevEndBar !== null && $startBar < ($prevEndBar - 1e-6)) {
                throw new InvalidArgumentException("Shot '{$id}' overlaps previous shot (starts at bar {$startBar} < {$prevEndBar}).");
            }

            $slowMo = isset($shot['slow_mo_factor']) ? (float) $shot['slow_mo_factor'] : 1.0;
            if (!is_finite($slowMo) || $slowMo <= 0.0 || $slowMo > 16.0) {
                throw new InvalidArgumentException("Shot '{$id}' has invalid slow_mo_factor.");
            }
            $trimIn = isset($shot['trim_in_seconds']) ? (float) $shot['trim_in_seconds'] : 0.0;
            if (!is_finite($trimIn) || $trimIn < 0.0) {
                throw new InvalidArgumentException("Shot '{$id}' has invalid trim_in_seconds.");
            }

            $finalDuration = $grid->barDurationSeconds($bars);
            $captureDuration = $grid->captureDurationSeconds($finalDuration, $slowMo);
            $planned[] = [
                'id' => $id,
                'clip_path' => $clipPath,
                'start_bar' => $startBar,
                'end_bar' => $startBar + $bars,
                'bars' => $bars,
                'start_seconds' => round($grid->barStartSeconds($startBar), 4),
                'final_duration_seconds' => round($finalDuration, 4),
                'capture_duration_seconds' => round($captureDuration, 4),
                'slow_mo_factor' => $slowMo,
                'speed_up_factor' => round(1.0 / $slowMo, 6),
                'trim_in_seconds' => $trimIn,
            ];

            $prevEndBar = $startBar + $bars;
            $totalFinalSeconds += $finalDuration;
        }

        return [
            'schema' => self::SCHEMA,
            'beat_grid' => $grid->toArray(),
            'shot_count' => count($planned),
            'total_duration_seconds' => round($totalFinalSeconds, 4),
            'shots' => $planned,
        ];
    }
}
