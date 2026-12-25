<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Capture\BeatGrid;
use Valgorithms\Rigmesh\Capture\CutlistPlanner;

final class BeatGridAndCutlistTest extends TestCase
{
    public function testBeatGridTimingAndSlowMoDuration(): void
    {
        // Rave storyboard: 140 BPM, 4 beats/bar => ~1.7143 s per bar.
        $grid = new BeatGrid(bpm: 140.0, beatsPerBar: 4, offsetSeconds: 0.25);
        self::assertEqualsWithDelta(60.0 / 140.0, $grid->beatDurationSeconds(), 1e-6);
        self::assertEqualsWithDelta(240.0 / 140.0, $grid->barDurationSeconds(1.0), 1e-6);
        self::assertEqualsWithDelta(0.25 + (4 * 240.0 / 140.0), $grid->barStartSeconds(4.0), 1e-6);
        self::assertEqualsWithDelta(8.0, $grid->captureDurationSeconds(4.0, 0.5), 1e-6);
    }

    public function testCutlistPlannerComputesOrderedReelAndRejectsOverlap(): void
    {
        $grid = new BeatGrid(bpm: 140.0);
        $cutlist = CutlistPlanner::plan($grid, [
            ['id' => 's01', 'clip_path' => 'takes/s01.mp4', 'start_bar' => 0, 'bars' => 2, 'slow_mo_factor' => 1.0],
            ['id' => 's02', 'clip_path' => 'takes/s02.mp4', 'start_bar' => 2, 'bars' => 4, 'slow_mo_factor' => 0.5],
        ]);
        self::assertSame(CutlistPlanner::SCHEMA, $cutlist['schema']);
        self::assertSame(2, $cutlist['shot_count']);
        self::assertSame(2.0, $cutlist['shots'][1]['speed_up_factor']);
        self::assertEqualsWithDelta($grid->barDurationSeconds(6.0), $cutlist['total_duration_seconds'], 0.001);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('overlaps');
        CutlistPlanner::plan($grid, [
            ['id' => 's01', 'clip_path' => 'takes/s01.mp4', 'start_bar' => 0, 'bars' => 4],
            ['id' => 's02', 'clip_path' => 'takes/s02.mp4', 'start_bar' => 2, 'bars' => 2],
        ]);
    }
}
