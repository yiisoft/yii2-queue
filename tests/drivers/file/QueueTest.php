<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\file;

use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use tests\app\EnvironmentJob;
use tests\app\PriorityJob;
use tests\app\RetryJob;
use tests\drivers\CliTestCase;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\console\Exception;
use yii\helpers\FileHelper;
use yii\queue\cli\WorkerEvent;
use yii\queue\ExecEvent;
use yii\queue\file\Command;
use yii\queue\file\FileSystemFailure;
use yii\queue\file\Queue;
use yii\queue\file\StatisticsProvider;

require_once __DIR__ . '/FileSystemFailure.php';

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
        $queue = clone $this->getQueue();
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $id = $queue->push($job);
        $this->assertIsInt($id);
        $attempts = [];
        $queue->on(Queue::EVENT_BEFORE_EXEC, static function (ExecEvent $event) use (&$attempts): void {
            $attempts[] = [$event->attempt, time()];
        });
        $deadline = hrtime(true) + 10_000_000_000;
        $queue->on(Queue::EVENT_WORKER_LOOP, static function (WorkerEvent $event) use ($queue, $id, $deadline): void {
            if ($queue->isDone($id)) {
                $event->exitCode = 0;
            } elseif (hrtime(true) >= $deadline) {
                self::fail('Timed out waiting for the file queue retry.');
            }
        });
        $this->createCommand($queue)->actionListen(1);

        $this->assertSame([1, 2], array_column($attempts, 0));
        $this->assertGreaterThanOrEqual($job->getTtr(), $attempts[1][1] - $attempts[0][1]);
        $this->assertSame('aa', file_get_contents($job->getFileName()));
    }

    public function testRetryInIsolatedWorker(): void
    {
        $queue = $this->getQueue();
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $id = $queue->push($job);
        $this->assertIsInt($id);
        $worker = $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $deadline = hrtime(true) + 10_000_000_000;
        while (!$queue->isDone($id) && $worker->isRunning() && hrtime(true) < $deadline) {
            usleep(50000);
        }

        $this->assertTrue($queue->isDone($id), $worker->getErrorOutput());
        $this->assertSame('aa', file_get_contents($job->getFileName()));
    }

    public function testInvalidListenTimeout(): void
    {
        $command = $this->createCommand($this->getQueue());
        $this->expectException(Exception::class);
        $command->actionListen(0);
    }

    #[TestWith([0])]
    #[TestWith(['1.5'])]
    #[TestWith(['1e0'])]
    #[TestWith(['9223372036854775808'])]
    public function testInvalidStatusId(int|string $id): void
    {
        $queue = $this->getQueue();
        $this->assertSame(1, $queue->push($this->createSimpleJob()));
        $this->assertTrue($queue->isWaiting('1'));

        $this->expectException(InvalidArgumentException::class);
        $queue->status($id);
    }

    public function testPriorityIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->priority(1)->push($this->createSimpleJob());
    }

    public function testCreatesDirectoryAndSetsFileMode(): void
    {
        $path = $this->getQueue()->path . '/mode-' . bin2hex(random_bytes(6));
        try {
            $queue = new Queue(['path' => $path, 'fileMode' => 0600]);
            $this->assertDirectoryExists($path);
            $this->assertSame(0, $queue->getStatisticsProvider()->getDoneCount());
            $id = $queue->push($this->createSimpleJob());
            $this->assertSame(0600, fileperms("$path/index.data") & 0777);
            $this->assertSame(0600, fileperms("$path/job$id.data") & 0777);
        } finally {
            FileHelper::removeDirectory($path);
        }
    }

    public function testDelayedJobsAreSortedByTimeThenId(): void
    {
        $queue = $this->getQueue();
        $later = $queue->delay(60)->push(new PriorityJob(['number' => 3]));
        $this->assertIsInt($later);
        $queue->delay(1)->push(new PriorityJob(['number' => 1]));
        $queue->delay(1)->push(new PriorityJob(['number' => 2]));
        sleep(1);
        $queue->run(false);

        $this->assertFileExists(PriorityJob::getFileName());
        $this->assertSame('12', file_get_contents(PriorityJob::getFileName()));
        $this->assertTrue($queue->isWaiting($later));
        $this->assertSame(1, $this->getStatistics()->getDelayedCount());
        $this->assertTrue($queue->remove($later));
        $this->assertSame(0, $this->getStatistics()->getDelayedCount());
    }

    public function testIndexCannotBeOpenedForWriting(): void
    {
        $queue = $this->getQueue();
        $path = "$queue->path/index.data";
        mkdir($path);
        try {
            $this->expectException(InvalidConfigException::class);
            $this->expectExceptionMessage("Unable to open index file: $path");
            $queue->clear();
        } finally {
            rmdir($path);
        }
    }

    /** @param class-string<\Throwable> $exception */
    #[TestWith(['flock', 'Unable to flock index file', InvalidConfigException::class])]
    #[TestWith(['stream_get_contents', 'Unable to read index file', RuntimeException::class])]
    #[TestWith(['glob', 'Unable to list job files', RuntimeException::class])]
    public function testClearReportsFileFailure(string $operation, string $message, string $exception): void
    {
        $queue = $this->getQueue();
        $queue->push($this->createSimpleJob());
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        FileSystemFailure::$operation = $operation;
        try {
            $queue->clear();
        } finally {
            FileSystemFailure::$operation = null;
            $this->assertSame(1, $queue->getStatisticsProvider()->getWaitingCount());
        }
    }

    #[TestWith(['remove'])]
    #[TestWith(['clear'])]
    #[TestWith(['reserve'])]
    public function testConcurrentChangeDuringJobRead(string $operation): void
    {
        $queue = $this->getQueue();
        $other = new Queue(['path' => $queue->path]);
        $job = $this->createSimpleJob();
        $id = $queue->push($job);
        $this->assertIsInt($id);
        $next = $this->createSimpleJob();

        FileSystemFailure::$afterRead = function () use ($other, $operation, $id, $next): void {
            FileSystemFailure::$afterRead = null;
            // Fail immediately instead of blocking if the reader still holds the index lock.
            $index = fopen("$other->path/index.data", 'r+');
            $this->assertIsResource($index);
            try {
                $this->assertTrue(flock($index, LOCK_EX | LOCK_NB));
            } finally {
                fclose($index);
            }

            if ($operation === 'reserve') {
                $other->messageHandler = static fn (): bool => false;
                $other->run(false);
            } elseif ($operation === 'remove') {
                $this->assertTrue($other->remove($id));
            } else {
                $other->clear();
            }
            $other->push($next);
        };
        try {
            $queue->run(false);
        } finally {
            FileSystemFailure::$afterRead = null;
        }

        $this->assertFileDoesNotExist($job->getFileName());
        $this->assertFileExists($next->getFileName());
        $this->assertSame($operation === 'reserve', $queue->isReserved($id));
    }

    public function testMissingJobCanBeRestored(): void
    {
        $queue = $this->getQueue();
        $job = $this->createSimpleJob();
        $id = $queue->push($job);
        $this->assertIsInt($id);
        $path = "$queue->path/job$id.data";
        rename($path, "$path.bak");
        try {
            $queue->run(false);
            $this->fail('A missing job must be reported.');
        } catch (RuntimeException $error) {
            $this->assertSame("Unable to read job file: $path", $error->getMessage());
        }

        $this->assertTrue($queue->isWaiting($id));
        $this->assertSame(0, $this->getStatistics()->getReservedCount());
        $this->assertSame(0, $this->getStatistics()->getDoneCount());
        rename("$path.bak", $path);
        $queue->run(false);
        $this->assertFileExists($job->getFileName());
        $this->assertTrue($queue->isDone($id));
    }

    public function testRemoveMissingJob(): void
    {
        $queue = $this->getQueue();
        $id = $queue->push($this->createSimpleJob());
        $this->assertIsInt($id);
        unlink("$queue->path/job$id.data");
        $this->assertTrue($queue->remove($id));
        $this->assertSame(0, $this->getStatistics()->getWaitingCount());
    }

    public function testStatisticsReportIndexReadFailure(): void
    {
        $this->getQueue()->push($this->createSimpleJob());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to read index file');
        FileSystemFailure::$operation = 'stream_get_contents';
        try {
            $this->getStatistics()->getWaitingCount();
        } finally {
            FileSystemFailure::$operation = null;
        }
    }

    public function testClear(): void
    {
        $queue = $this->getQueue();
        $queue->push($this->createSimpleJob());
        $queue->delay(60)->push($this->createSimpleJob());
        $this->assertNotEmpty(glob($queue->path . '/job*.data'));
        $this->assertEquals(1, $this->getStatistics()->getWaitingCount());
        $this->assertEquals(1, $this->getStatistics()->getDelayedCount());

        $this->createCommand($queue)->actionClear();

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

        $this->runProcess(['php', 'yii', 'queue/clear', '--interactive=0']);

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
        $queue = $this->getQueue();
        $command = $this->createCommand($queue);
        $id = $queue->push($this->createSimpleJob());
        $this->assertIsInt($id);
        $command->actionRemove($id);
        $this->assertFileDoesNotExist("$queue->path/job$id.data");
        $this->assertSame(0, $this->getStatistics()->getWaitingCount());

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('The job is not found.');
        $command->actionRemove($id);
    }

    public function testRemoveReservedJob(): void
    {
        $queue = $this->getQueue();
        $first = $queue->push($this->createSimpleJob());
        $second = $queue->push($this->createSimpleJob());
        $this->assertIsInt($first);
        $this->assertIsInt($second);
        $queue->messageHandler = function (): bool {
            static $calls = 0;
            $this->assertLessThanOrEqual(2, ++$calls);
            return false;
        };
        $queue->run(false);

        $this->assertSame(2, $this->getStatistics()->getReservedCount());
        $this->assertSame(0, $this->getStatistics()->getDoneCount());
        $this->assertTrue($queue->remove($second));
        $this->assertSame(1, $this->getStatistics()->getReservedCount());
        $this->assertTrue($queue->isReserved($first));
        $this->assertFileExists("$queue->path/job$first.data");
        $this->assertFileDoesNotExist("$queue->path/job$second.data");
        $this->assertFalse($queue->remove($second));
        $this->assertTrue($queue->remove($first));
    }

    public function testRunAfterRemovingFirstDelayedJob(): void
    {
        $queue = $this->getQueue();
        $removedId = $queue->delay(1)->push($this->createSimpleJob());
        $this->assertIsInt($removedId);
        $job = $this->createSimpleJob();
        $queue->delay(1)->push($job);

        $this->runProcess(['php', 'yii', 'queue/remove', $removedId]);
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
        $queue = $this->getQueue();
        $queue->messageHandler = function (int $id) use ($queue): bool {
            $this->assertTrue($queue->isReserved($id));
            $this->assertFalse($queue->isWaiting($id));
            $this->assertSame(1, $this->getStatistics()->getReservedCount());
            $this->assertSame(0, $this->getStatistics()->getDoneCount());
            return true;
        };

        $id = $queue->push($this->createSimpleJob());
        $this->assertIsInt($id);
        $queue->run(false);
        $this->assertTrue($queue->isDone($id));
        $this->assertSame(1, $this->getStatistics()->getDoneCount());
    }

    public function testStatisticsProviderAllowsUntypedIndexOverride(): void
    {
        $provider = new class($this->getQueue()) extends StatisticsProvider {
            #[\Override]
            protected function getIndexData()
            {
                return ['lastId' => 3, 'reserved' => ['job1' => [1, 30, 1, 1]]];
            }
        };

        $this->assertSame(2, $provider->getDoneCount());
    }

    public function testDoneCount(): void
    {
        $this->getQueue()->push($this->createSimpleJob());
        $this->runProcess(['php', 'yii', 'queue/run']);
        $this->assertSame(1, $this->getStatistics()->getDoneCount());
    }

    private function createCommand(Queue $queue): Command
    {
        $app = Yii::$app;
        $this->assertNotNull($app);

        return new Command('file-queue', $app, ['queue' => $queue, 'interactive' => false]);
    }

    #[\Override]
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
