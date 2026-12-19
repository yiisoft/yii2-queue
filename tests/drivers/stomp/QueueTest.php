<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\stomp;

use Enqueue\Stomp\BufferedStompClient;
use Enqueue\Stomp\ExtensionType;
use Enqueue\Stomp\StompContext;
use Enqueue\Stomp\StompDestination;
use Enqueue\Stomp\StompMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Producer;
use tests\app\RetryJob;
use tests\drivers\CliTestCase;
use Yii;
use yii\base\Application;
use yii\base\NotSupportedException;
use yii\console\Exception;
use yii\queue\cli\WorkerEvent;
use yii\queue\ExecEvent;
use yii\queue\stomp\Command;
use yii\queue\stomp\Queue;

final class QueueTest extends CliTestCase
{
    public function testListen(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen']);
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);

        $this->assertSimpleJobDone($job);
    }

    public function testRetry(): void
    {
        Yii::$app?->trigger(Application::EVENT_AFTER_REQUEST);
        $producer = clone $this->getQueue();
        $producer->queueName = 'retry-' . bin2hex(random_bytes(8));
        $queue = new Queue([
            'queueName' => $producer->queueName,
            'host' => $producer->host,
            'port' => $producer->port,
            'user' => $producer->user,
            'password' => $producer->password,
            'readTimeOut' => 500,
            'sync' => true,
        ]);
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $attempts = [];
        $finished = false;
        $queue->on(Queue::EVENT_AFTER_ERROR, static function (ExecEvent $event) use (&$attempts, &$finished): void {
            $attempts[] = $event->attempt;
            $finished = !$event->retry;
        });
        $queue->on(Queue::EVENT_WORKER_LOOP, static function (WorkerEvent $event) use ($producer, $job, &$finished): void {
            static $iteration = 0;
            static $deadline = null;
            if ($finished) {
                // The worker has acknowledged the final attempt before starting this iteration.
                $event->exitCode = 0;
            } elseif (++$iteration === 2) {
                // Let the consumer subscribe before publishing the job.
                $producer->push($job);
                $deadline = hrtime(true) + 15_000_000_000;
            } elseif ($deadline !== null && hrtime(true) >= $deadline) {
                self::fail('Timed out waiting for the STOMP retry to finish.');
            }
        });
        try {
            $this->createCommand($queue)->runAction('listen', [1]);
        } finally {
            $queue->off(Queue::EVENT_WORKER_LOOP);
            $queue->off(Queue::EVENT_AFTER_ERROR);
            Yii::$app?->trigger(Application::EVENT_AFTER_REQUEST);
        }

        $this->assertSame([1, 2], $attempts);
        $this->assertSame('aa', file_get_contents($job->getFileName()));
    }

    public function testRunRedeliversMessageWithoutId(): void
    {
        $queue = $this->createPartialMock(Queue::class, ['open']);
        $queue->queueName = 'retry-test';
        $destination = $this->callback(static fn (StompDestination $target): bool =>
            $target->getQueueName() === '/queue/retry-test');

        $message = new StompMessage('payload');
        $message->setRedelivered(true);
        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->exactly(2))->method('receiveNoWait')->willReturn($message, null);
        $consumer->expects($this->once())->method('acknowledge')->with($message);

        $producer = $this->createMock(Producer::class);
        $producer->expects($this->once())->method('send')->with(
            $destination,
            $this->callback(static fn (StompMessage $retry): bool =>
                $retry->getBody() === 'payload'
                && $retry->getMessageId() !== null
                && !$retry->isRedelivered()
                && $retry->getProperty(Queue::ATTEMPT) === 2)
        );

        $context = $this->getMockBuilder(StompContext::class)
            ->setConstructorArgs([$this->createStub(BufferedStompClient::class), ExtensionType::ACTIVEMQ])
            ->onlyMethods(['createConsumer', 'createProducer'])
            ->getMock();
        $context->expects($this->once())->method('createConsumer')->with($destination)->willReturn($consumer);
        $context->expects($this->once())->method('createProducer')->willReturn($producer);

        $queue->expects($this->atLeastOnce())->method('open')->willReturn($context);
        $this->createCommand($queue)->runAction('run');
    }

    public function testInvalidListenTimeout(): void
    {
        $command = $this->createCommand($this->getQueue());
        $this->expectException(Exception::class);
        $command->actionListen(0);
    }

    public function testDelayIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->delay(1)->push($this->createSimpleJob());
    }

    public function testPriorityIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->priority(1)->push($this->createSimpleJob());
    }

    public function testStatus(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->isWaiting('id');
    }

    private function createCommand(Queue $queue): Command
    {
        $app = Yii::$app;
        $this->assertNotNull($app);

        return new Command('stomp-queue', $app, ['queue' => $queue, 'isolate' => false]);
    }

    #[\Override]
    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('stompQueue', Queue::class);
    }
}
