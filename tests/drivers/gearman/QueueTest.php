<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\gearman;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use tests\app\PriorityJob;
use tests\drivers\CliTestCase;
use Yii;
use yii\base\NotSupportedException;
use yii\queue\cli\WorkerEvent;
use yii\queue\gearman\Command;
use yii\queue\gearman\Queue;

/**
 * Gearman Queue Test.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
#[RequiresPhpExtension('gearman')]
final class QueueTest extends CliTestCase
{
    public function testRun(): void
    {
        $job = $this->createSimpleJob();
        $queue = $this->getQueue();
        $queue->push($job);
        $this->createCommand($queue)->runAction('run');

        $this->assertSimpleJobDone($job);
    }

    public function testPriority(): void
    {
        $this->getQueue()->priority('high')->push(new PriorityJob(['number' => 1]));
        $this->getQueue()->priority('low')->push(new PriorityJob(['number' => 5]));
        $this->getQueue()->priority('norm')->push(new PriorityJob(['number' => 3]));
        $this->getQueue()->priority('norm')->push(new PriorityJob(['number' => 4]));
        $this->getQueue()->priority('high')->push(new PriorityJob(['number' => 2]));
        $this->runProcess(['php', 'yii', 'queue/run']);

        $this->assertEquals('12345', file_get_contents(PriorityJob::getFileName()));
    }

    public function testStatus(): void
    {
        $queue = clone $this->getQueue();
        $queue->channel = 'status-' . bin2hex(random_bytes(8));
        $id = $queue->push($this->createSimpleJob());
        $this->assertNotNull($id);
        $this->assertTrue($queue->isWaiting($id));

        $reserved = false;
        $queue->on(Queue::EVENT_BEFORE_EXEC, static function () use ($queue, $id, &$reserved): void {
            $reserved = $queue->isReserved($id);
        });
        $queue->on(Queue::EVENT_WORKER_LOOP, static function (WorkerEvent $event): void {
            static $iterations = 0;
            $event->exitCode = ++$iterations > 1 ? 0 : null;
        });
        $this->createCommand($queue)->runAction('listen');

        $this->assertTrue($reserved);
        $this->assertTrue($queue->isDone($id));
    }

    public function testDelayIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->delay(1)->push($this->createSimpleJob());
    }

    public function testListen(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen']);
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);

        $this->assertSimpleJobDone($job);
    }

    #[\Override]
    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('gearmanQueue', Queue::class);
    }

    private function createCommand(Queue $queue): Command
    {
        $app = Yii::$app;
        $this->assertNotNull($app);

        return new Command('gearman-queue', $app, ['queue' => $queue, 'isolate' => false]);
    }
}
