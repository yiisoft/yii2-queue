<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\beanstalk;

use Pheanstalk\Values\TubeName;
use Pheanstalk\Values\TubeStats;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use tests\TestCase;
use yii\base\Module;
use yii\console\Exception;
use yii\queue\beanstalk\Command;
use yii\queue\beanstalk\InfoAction;
use yii\queue\beanstalk\Queue;

final class CommandTest extends TestCase
{
    private function command(Queue $queue): Command
    {
        return new Command('queue', new Module('test'), ['queue' => $queue, 'color' => false]);
    }

    /** @return iterable<string, array{string, bool, int}> */
    public static function workerActions(): iterable
    {
        yield 'run' => ['run', false, 0];
        yield 'listen' => ['listen', true, 5];
    }

    #[DataProvider('workerActions')]
    public function testWorkerAction(string $action, bool $repeat, int $timeout): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->once())->method('run')->with($repeat, $timeout)->willReturn(7);
        $command = $this->command($queue);

        $this->assertContains('isolate', $command->options($action));
        $this->assertSame(7, $repeat ? $command->actionListen($timeout) : $command->actionRun());
    }

    public function testInvalidTimeout(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->never())->method('run');
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Timeout must be greater than zero.');
        $this->command($queue)->actionListen(0);
    }

    public function testRemove(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->exactly(2))->method('remove')->with(42)->willReturn(true, false);
        $command = $this->command($queue);
        $command->actionRemove(42);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The job is not found.');
        $command->actionRemove(42);
    }

    public function testInfo(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->once())->method('getStatsTube')->willReturn(
            new TubeStats(new TubeName('orders'), 0, 3, 0, 0, 0, 3, 1, 0, 0, 0, 0, 0, 0)
        );

        $output = $this->infoOutput($queue);
        $this->assertStringContainsString('- name: orders', $output);
        $this->assertStringContainsString('- currentJobsReady: 3', $output);
    }

    public function testMissingTube(): void
    {
        $queue = $this->createMock(Queue::class);
        $queue->expects($this->once())->method('getStatsTube')->willThrowException(new RuntimeException());

        $this->assertStringEndsWith('Tube not found or empty', $this->infoOutput($queue));
    }

    private function infoOutput(Queue $queue): string
    {
        $command = $this->command($queue);
        $this->assertNotContains('isolate', $command->options('info'));
        $action = $command->createAction($command->defaultAction);
        $this->assertInstanceOf(InfoAction::class, $action);

        return $this->captureStdout($action->run(...));
    }
}
