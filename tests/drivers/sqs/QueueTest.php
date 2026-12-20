<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\sqs;

use Aws\Sqs\SqsClient;
use PHPUnit\Framework\Attributes\TestWith;
use tests\app\RetryJob;
use tests\drivers\CliTestCase;
use Yii;
use yii\base\NotSupportedException;
use yii\console\Exception;
use yii\queue\cli\WorkerEvent;
use yii\queue\ExecEvent;
use yii\queue\serializers\JsonSerializer;
use yii\queue\sqs\Command;
use yii\queue\sqs\Queue;

/**
 * SQS Queue Test.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
final class QueueTest extends CliTestCase
{
    public function testRun(): void
    {
        $job = $this->createSimpleJob();
        $queue = $this->getQueue();
        $queue->push($job);
        $this->createCommand($queue)->runAction('run');

        $this->assertFileExists($job->getFileName());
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
        $this->assertNotNull($id);

        $attempts = [];
        $queue->on(Queue::EVENT_AFTER_ERROR, static function (ExecEvent $event) use ($id, &$attempts): void {
            if ($event->id === $id) {
                $attempts[] = [$event->attempt, $event->ttr];
            }
        });
        $deadline = hrtime(true) + 15_000_000_000;
        $queue->on(Queue::EVENT_WORKER_LOOP, static function (WorkerEvent $event) use (&$attempts, $deadline): void {
            if (count($attempts) >= 2) {
                $event->exitCode = 0;
            } elseif (hrtime(true) >= $deadline) {
                self::fail('Timed out waiting for the SQS retry.');
            }
        });
        $this->createCommand($queue)->runAction('listen', [1]);

        $this->assertSame([[1, 2], [2, 2]], $attempts);
        $this->assertSame('aa', file_get_contents($job->getFileName()));
    }

    public function testClear(): void
    {
        $queue = $this->getQueue();
        $job = $this->createSimpleJob();
        $queue->push($job);
        $command = $this->createCommand($queue);

        $output = $this->captureStdout($command->actionClear(...));
        $this->assertSame("Queue has been cleared.\n", $output);
        $command->runAction('run');
        $this->assertFileDoesNotExist($job->getFileName());
    }

    #[TestWith([0])]
    #[TestWith([21])]
    public function testInvalidListenTimeout(int $timeout): void
    {
        $command = $this->createCommand($this->getQueue());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Timeout must be between 1 and 20');
        $command->actionListen($timeout);
    }

    public function testPriorityIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->priority(1)->push($this->createSimpleJob());
    }

    public function testStatusIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->status('id');
    }

    public function testHandle(): void
    {
        $job = $this->createSimpleJob();
        $message = (new JsonSerializer())->serialize($job);

        $this->assertTrue($this->getQueue()->handle('id', $message, 30, 1));
        $this->assertFileExists($job->getFileName());
    }

    public function testClientWithoutExplicitCredentials(): void
    {
        $queue = new class(['region' => 'us-east-1']) extends Queue {
            #[\Override]
            public function getClient(): SqsClient
            {
                return parent::getClient();
            }
        };

        $key = getenv('AWS_ACCESS_KEY_ID');
        $secret = getenv('AWS_SECRET_ACCESS_KEY');
        try {
            putenv('AWS_ACCESS_KEY_ID=test-key');
            putenv('AWS_SECRET_ACCESS_KEY=test-secret');
            $credentials = $queue->getClient()->getCredentials()->wait();
            $this->assertSame('test-key', $credentials->getAccessKeyId());
            $this->assertSame('test-secret', $credentials->getSecretKey());
        } finally {
            putenv($key === false ? 'AWS_ACCESS_KEY_ID' : "AWS_ACCESS_KEY_ID=$key");
            putenv($secret === false ? 'AWS_SECRET_ACCESS_KEY' : "AWS_SECRET_ACCESS_KEY=$secret");
        }
    }

    private function createCommand(Queue $queue): Command
    {
        $app = Yii::$app;
        $this->assertNotNull($app);

        return new Command('sqs-queue', $app, [
            'queue' => $queue,
            'isolate' => false,
            'interactive' => false,
        ]);
    }

    #[\Override]
    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('sqsQueue', Queue::class);
    }
}
