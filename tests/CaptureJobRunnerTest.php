<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Capture\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use Valgorithms\Rigmesh\Capture\CaptureJobRunner;
use Valgorithms\Rigmesh\Jobs\JobDispatcher;
use Valgorithms\Rigmesh\Jobs\JobManager;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

final class CaptureJobRunnerTest extends TestCase
{
    public function testRegistersAndExecutesCaptureQaWorkload(): void
    {
        $loop = new StreamSelectLoop();
        $jobs = new JobManager();
        $registry = new RunnerRegistry();
        $commands = [];

        CaptureJobRunner::registerAll($registry, 'ffmpeg', static function (array $argv) use (&$commands): string {
            $commands[] = $argv;
            if (in_array('framemd5', $argv, true)) {
                $lines = [];
                for ($i = 0; $i < 25; $i++) {
                    $lines[] = "0, {$i}, {$i}, 1, 10, hash{$i}";
                }

                return implode("\n", $lines);
            }
            if (in_array('signalstats,metadata=mode=print:file=-', $argv, true)) {
                return implode("\n", array_fill(0, 25, 'lavfi.signalstats.YAVG=100.0'));
            }

            return '';
        });

        $dispatcher = new JobDispatcher($jobs, $registry, $loop);
        $dispatcher->start();
        $jobs->submit('capture.qa', ['clip_path' => 'takes/s01.mp4', 'capture_fps' => 25], jobId: 'job_qa_1');
        $jobs->submit('capture.remap', ['input_path' => 'in.mp4', 'output_path' => 'out.mp4', 'speed_factor' => 2.0], jobId: 'job_remap_1');

        $loop->addTimer(0.1, static fn () => $loop->stop());
        $loop->run();

        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_qa_1')['state'] ?? null);
        self::assertTrue($jobs->status('job_qa_1')['result_summary']['passed'] ?? false);
        self::assertSame(1, $jobs->artifacts('job_qa_1')['count']);
        self::assertSame(JobManager::STATE_SUCCEEDED, $jobs->status('job_remap_1')['state'] ?? null);
        self::assertCount(3, $commands);
        $dispatcher->stop();
    }
}
