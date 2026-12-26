<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture;

use Closure;
use InvalidArgumentException;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Jobs\JobExecutionContext;
use Valgorithms\Rigmesh\Jobs\JobRunnerInterface;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * `rigmesh-jobs` runner executing `capture.qa`, `capture.remap`,
 * `capture.contact_sheet`, and `capture.assemble` workloads.
 */
final class CaptureJobRunner implements JobRunnerInterface
{
    /** @var list<string> */
    public const array WORKLOADS = [
        'capture.qa',
        'capture.remap',
        'capture.contact_sheet',
        'capture.assemble',
    ];

    /** @var Closure(list<string>): string */
    private readonly Closure $executor;
    private readonly bool $hasCustomExecutor;

    /**
     * @param (callable(list<string>): string)|null $executor Optional command executor returning stdout
     */
    public function __construct(
        private readonly string $ffmpegBin = 'ffmpeg',
        ?callable $executor = null,
    ) {
        $this->hasCustomExecutor = $executor !== null;
        $this->executor = $executor !== null
            ? ($executor instanceof Closure ? $executor : Closure::fromCallable($executor))
            : static fn (array $argv): string => TakeQualityAnalyzer::runCommandCapture($argv);
    }

    public static function registerAll(RunnerRegistry $registry, string $ffmpegBin = 'ffmpeg', ?callable $executor = null): void
    {
        $runner = new self($ffmpegBin, $executor);
        foreach (self::WORKLOADS as $workloadId) {
            $registry->register($workloadId, $runner);
        }
    }

    public function execute(JobExecutionContext $context): PromiseInterface
    {
        try {
            return resolve(match ($context->workloadId) {
                'capture.qa' => $this->runQa($context),
                'capture.remap' => $this->runRemap($context),
                'capture.contact_sheet' => $this->runContactSheet($context),
                'capture.assemble' => $this->runAssemble($context),
                default => throw new InvalidArgumentException("Unsupported capture workload: '{$context->workloadId}'."),
            });
        } catch (Throwable $e) {
            return reject($e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function runQa(JobExecutionContext $context): array
    {
        $p = $context->params;
        $clip = self::requireString($p, 'clip_path');
        $fps = isset($p['capture_fps']) ? (float) $p['capture_fps'] : 25.0;
        $slowMo = isset($p['slow_mo_factor']) ? (float) $p['slow_mo_factor'] : 1.0;
        $minUniqueFps = isset($p['min_unique_fps']) ? (float) $p['min_unique_fps'] : 22.0;
        $maxHold = isset($p['max_hold_frames']) ? (int) $p['max_hold_frames'] : 2;
        $maxFlash = isset($p['max_flashes_per_second']) ? (float) $p['max_flashes_per_second'] : 3.0;
        $threshold = isset($p['luma_delta_threshold']) ? (float) $p['luma_delta_threshold'] : 20.0;

        if (!$this->hasCustomExecutor) {
            $report = TakeQualityAnalyzer::inspectClipWithFfmpeg(
                clipPath: $clip,
                captureFps: $fps,
                slowMoFactor: $slowMo,
                ffmpegBin: $this->ffmpegBin,
                minUniqueFps: $minUniqueFps,
                maxHoldFrames: $maxHold,
                maxFlashesPerSecond: $maxFlash,
                lumaDeltaThreshold: $threshold,
            );
        } else {
            $md5Out = ($this->executor)(FfmpegCommandBuilder::buildFrameMd5Command($this->ffmpegBin, $clip));
            $lumaOut = ($this->executor)(FfmpegCommandBuilder::buildLumaProbeCommand($this->ffmpegBin, $clip));
            $report = TakeQualityAnalyzer::evaluate(
                frameHashes: TakeQualityAnalyzer::parseFramemd5($md5Out),
                lumaSeries: TakeQualityAnalyzer::parseSignalstatsYavg($lumaOut),
                captureFps: $fps,
                slowMoFactor: $slowMo,
                minUniqueFps: $minUniqueFps,
                maxHoldFrames: $maxHold,
                maxFlashesPerSecond: $maxFlash,
                lumaDeltaThreshold: $threshold,
                provenance: 'measured',
            );
        }

        $data = $report->toArray();
        $context->log($report->passed ? 'Take QA passed.' : 'Take QA failed: ' . implode('; ', $report->failures), $report->passed ? 'info' : 'warn');
        $context->attachArtifact(['kind' => 'capture_qa', ...$data]);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function runRemap(JobExecutionContext $context): array
    {
        $p = $context->params;
        $cmd = FfmpegCommandBuilder::buildTimeRemapCommand(
            ffmpegBin: $this->ffmpegBin,
            inputPath: self::requireString($p, 'input_path'),
            outputPath: self::requireString($p, 'output_path'),
            speedFactor: isset($p['speed_factor']) ? (float) $p['speed_factor'] : 1.0,
            targetFps: isset($p['target_fps']) ? (int) $p['target_fps'] : 25,
            codec: isset($p['codec']) && is_string($p['codec']) ? $p['codec'] : 'libx264',
        );
        ($this->executor)($cmd);
        $meta = ['kind' => 'remapped_clip', 'speed_factor' => isset($p['speed_factor']) ? (float) $p['speed_factor'] : 1.0, 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runContactSheet(JobExecutionContext $context): array
    {
        $p = $context->params;
        $cmd = FfmpegCommandBuilder::buildContactSheetCommand(
            ffmpegBin: $this->ffmpegBin,
            inputPath: self::requireString($p, 'input_path'),
            outputPath: self::requireString($p, 'output_path'),
            columns: isset($p['columns']) ? (int) $p['columns'] : 4,
            rows: isset($p['rows']) ? (int) $p['rows'] : 3,
            tileWidth: isset($p['tile_width']) ? (int) $p['tile_width'] : 480,
            intervalSeconds: isset($p['interval_seconds']) ? (float) $p['interval_seconds'] : 1.0,
        );
        ($this->executor)($cmd);
        $meta = ['kind' => 'contact_sheet', 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @return array<string, mixed>
     */
    private function runAssemble(JobExecutionContext $context): array
    {
        $p = $context->params;
        $cmd = FfmpegCommandBuilder::buildConcatReelCommand(
            ffmpegBin: $this->ffmpegBin,
            concatListFile: self::requireString($p, 'concat_list_file'),
            outputPath: self::requireString($p, 'output_path'),
            audioTrackPath: isset($p['audio_track_path']) && is_string($p['audio_track_path']) ? $p['audio_track_path'] : null,
            audioOffsetSeconds: isset($p['audio_offset_seconds']) ? (float) $p['audio_offset_seconds'] : null,
            codec: isset($p['codec']) && is_string($p['codec']) ? $p['codec'] : 'libx264',
        );
        ($this->executor)($cmd);
        $meta = ['kind' => 'assembled_reel', 'provenance' => 'measured'];
        $context->attachArtifact($meta);

        return ['ok' => true, ...$meta];
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function requireString(array $params, string $key): string
    {
        $val = $params[$key] ?? null;
        if (!is_string($val) || trim($val) === '' || str_contains($val, "\0")) {
            throw new RuntimeException("Missing or invalid parameter '{$key}'.");
        }

        return $val;
    }
}
