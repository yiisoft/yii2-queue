<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\file;

use tests\app\EnvironmentJob;
use tests\app\RetryJob;
use tests\drivers\CliTestCase;
use Yii;
use yii\queue\cli\WorkerEvent;
use yii\queue\file\Command;
use yii\queue\file\Queue;
use yii\queue\file\StatisticsProvider;

/**
 * File Queue Test.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
final class QueueTest extends CliTestCase
{
    public function testRun(): void
    {
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);
        $this->runProcess(['php', 'yii', 'queue/run']);

        $this->assertSimpleJobDone($job);
    }

    public function testIsolatedJobReceivesPhpOnlyEnvironmentVariable(): void
    {
        $app = Yii::$app;
        $this->assertNotNull($app);
        $queue = $this->getQueue();
        $command = new Command('file-queue', $app, ['queue' => $queue]);
        $name = uniqid('YII_QUEUE_TEST_', true);
        $job = new EnvironmentJob(['uid' => $name]);
        $queue->push($job);

        // Set the variable in the worker itself so only the isolated job can read it via getenv().
        $this->assertFalse(getenv($name));
        $script = $_SERVER['SCRIPT_FILENAME'];
        try {
            $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../../yii';
            $_ENV[$name] = 'from-php';
            $command->runAction('run');
        } finally {
            unset($_ENV[$name]);
            $_SERVER['SCRIPT_FILENAME'] = $script;
        }

        $this->assertSame('from-php', file_get_contents($job->getFileName()));
    }

    public function testWorkerPidIsClearedWhenStartHandlerStopsWorker(): void
    {
        $queue = new Queue(['path' => $this->getQueue()->path]);
        $queue->on(Queue::EVENT_WORKER_START, static function (WorkerEvent $event) {
            $event->exitCode = 7;
        });

        $this->assertSame(7, $queue->run(false));
        $this->assertNull($queue->getWorkerPid());
    }

    public function testStatus(): void
    {
        $job = $this->createSimpleJob();
        $id = $this->getQueue()->push($job);
        $this->assertNotNull($id);
        $isWaiting = $this->getQueue()->isWaiting($id);
        $this->runProcess(['php', 'yii', 'queue/run']);
        $isDone = $this->getQueue()->isDone($id);

        $this->assertTrue($isWaiting);
        $this->assertTrue($isDone);
    }

    public function testListen(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);

        $this->assertSimpleJobDone($job);
    }

    public function testLater(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $job = $this->createSimpleJob();
        $pushedAt = time();
        $this->getQueue()->delay(2)->push($job);

        $this->assertSimpleJobLaterDone($job, 2, $pushedAt);
    }

    public function testRetry(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $this->getQueue()->push($job);
        sleep(6);

        $this->assertFileExists($job->getFileName());
        $this->assertEquals('aa', file_get_contents($job->getFileName()));
    }

    public function testClear(): void
    {
        $queue = $this->getQueue();
        $queue->push($this->createSimpleJob());
        $queue->delay(60)->push($this->createSimpleJob());
        $this->assertNotEmpty(glob($queue->path . '/job*.data'));
        $this->assertEquals(1, $this->getStatistics()->getWaitingCount());
        $this->assertEquals(1, $this->getStatistics()->getDelayedCount());

        $queue->clear();

        $this->assertEmpty(glob($queue->path . '/job*.data'));
        $indexFile = $queue->path . '/index.data';
        $this->assertFileExists($indexFile);
        $index = unserialize((string) file_get_contents($indexFile));
        $this->assertSame([
            'lastId' => 2,
            'waiting' => [],
            'delayed' => [],
            'reserved' => [],
        ], $index);
        $this->assertEquals(0, $this->getStatistics()->getWaitingCount());
        $this->assertEquals(0, $this->getStatistics()->getDelayedCount());
        $this->assertEquals(0, $this->getStatistics()->getReservedCount());

        $this->runProcess(['php', 'yii', 'queue/run']);

        $id = $queue->push($this->createSimpleJob());
        $this->assertSame(3, $id);
    }

    public function testClearDoesNotReuseJobId(): void
    {
        $queue = $this->getQueue();
        $firstId = $queue->push($this->createSimpleJob());
        $this->assertIsInt($firstId);

        $queue->clear();

        $secondId = $queue->push($this->createSimpleJob());
        $this->assertIsInt($secondId);
        $this->assertNotSame($firstId, $secondId);
        $this->assertFileExists($queue->path . "/job$secondId.data");
        $this->assertTrue($queue->isWaiting($secondId));
        $this->assertFalse($queue->isWaiting($firstId));
        $this->assertFalse($queue->remove($firstId));
        $this->assertFileExists($queue->path . "/job$secondId.data");
    }

    public function testClearDuringExecutionKeepsTheNewJob(): void
    {
        $queue = $this->getQueue();
        $newId = null;
        $queue->messageHandler = function () use ($queue, &$newId) {
            $queue->clear();
            $newId = $queue->delay(30)->push($this->createSimpleJob());

            return true;
        };
        $queue->push($this->createSimpleJob());
        $queue->run(false);

        $this->assertIsInt($newId);
        $this->assertFileExists($queue->path . "/job$newId.data");
        $this->assertTrue($queue->isWaiting($newId));
        $this->assertEquals(1, $this->getStatistics()->getDelayedCount());
    }

    public function testRemove(): void
    {
        $id = $this->getQueue()->push($this->createSimpleJob());
        $this->assertFileExists($this->getQueue()->path . "/job$id.data");
        $this->runProcess(['php', 'yii', 'queue/remove', $id]);

        $this->assertFileDoesNotExist($this->getQueue()->path . "/job$id.data");
    }

    public function testRunAfterRemovingFirstDelayedJob(): void
    {
        $queue = $this->getQueue();
        $removedId = $queue->delay(1)->push($this->createSimpleJob());
        $this->assertIsInt($removedId);
        $job = $this->createSimpleJob();
        $queue->delay(1)->push($job);

        $this->assertTrue($queue->remove($removedId));
        sleep(1);
        $queue->run(false);

        $this->assertFileExists($job->getFileName());
    }

    public function testWaitingCount(): void
    {
        $this->getQueue()->push($this->createSimpleJob());

        $this->assertEquals(1, $this->getStatistics()->getWaitingCount());
    }

    public function testDelayedCount(): void
    {
        $this->getQueue()->delay(5)->push($this->createSimpleJob());

        $this->assertEquals(1, $this->getStatistics()->getDelayedCount());
    }

    public function testReservedCount(): void
    {
        $this->getQueue()->messageHandler = function () {
            $this->assertEquals(1, $this->getStatistics()->getReservedCount());
            return true;
        };

        $this->getQueue()->push($this->createSimpleJob());
        $this->getQueue()->run(false);
    }

    public function testDoneCount(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);

        $this->assertSimpleJobDone($job);

        $this->assertEquals(1, $this->getStatistics()->getDoneCount());
    }

    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('fileQueue', Queue::class);
    }

    private function getStatistics(): StatisticsProvider
    {
        return $this->getQueue()->getStatisticsProvider();
    }

    protected function tearDown(): void
    {
        $this->getQueue()->messageHandler = null;
        parent::tearDown();
        $this->removeRuntimeFiles('queue/*');
    }
}
