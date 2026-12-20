<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\sqs;

use Aws\MockHandler;
use Aws\Result;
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
        [$queue, $client] = $this->createQueueWithClient($this->getQueue());
        $name = 'yii2-queue-retry-' . bin2hex(random_bytes(12));
        $queue->url = $client->createQueue(['QueueName' => $name])['QueueUrl'];
        try {
            $this->assertRetry($queue);
        } finally {
            $client->deleteQueue(['QueueUrl' => $queue->url]);
        }
    }

    private function assertRetry(Queue $queue): void
    {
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

    #[TestWith(['jobs'])]
    #[TestWith(['jobs.fifo'])]
    public function testClear(string $name): void
    {
        $handler = new MockHandler([new Result()]);
        $client = new SqsClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => false,
            'handler' => $handler,
        ]);
        $queue = $this->createPartialMock(Queue::class, ['getClient']);
        $queue->expects($this->once())->method('getClient')->willReturn($client);
        $url = "https://sqs.us-east-1.amazonaws.com/000000000000/$name";
        $queue->url = $url;
        $command = $this->createCommand($queue);

        $output = $this->captureStdout($command->actionClear(...));

        $this->assertSame('PurgeQueue', $handler->getLastCommand()->getName());
        $this->assertSame($url, $handler->getLastCommand()['QueueUrl']);
        $this->assertSame("Queue has been cleared.\n", $output);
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
        $key = getenv('AWS_ACCESS_KEY_ID');
        $secret = getenv('AWS_SECRET_ACCESS_KEY');
        try {
            putenv('AWS_ACCESS_KEY_ID=test-key');
            putenv('AWS_SECRET_ACCESS_KEY=test-secret');
            [, $client] = $this->createQueueWithClient();
            $credentials = $client->getCredentials()->wait();
            $this->assertSame('test-key', $credentials->getAccessKeyId());
            $this->assertSame('test-secret', $credentials->getSecretKey());
        } finally {
            putenv($key === false ? 'AWS_ACCESS_KEY_ID' : "AWS_ACCESS_KEY_ID=$key");
            putenv($secret === false ? 'AWS_SECRET_ACCESS_KEY' : "AWS_SECRET_ACCESS_KEY=$secret");
        }
    }

    /** @return array{Queue, SqsClient} */
    private function createQueueWithClient(?Queue $config = null): array
    {
        $options = [
            'region' => $config->region ?? 'us-east-1',
            'endpoint' => $config?->endpoint,
            'key' => $config?->key,
            'secret' => $config?->secret,
        ];
        $queue = new class($options) extends Queue {
            #[\Override]
            public function getClient(): SqsClient
            {
                return parent::getClient();
            }
        };

        return [$queue, $queue->getClient()];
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
