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
use Enqueue\Stomp\StompMessage;
use Interop\Queue\Consumer;
use Interop\Queue\Producer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRetry(): void
    {
        $producer = $this->getQueue();
        $producer->queueName = 'retry-' . bin2hex(random_bytes(8));
        $queue = new Queue([
            'queueName' => $producer->queueName,
            'host' => $producer->host,
            'port' => $producer->port,
            'user' => $producer->user,
            'password' => $producer->password,
            'readTimeOut' => 500,
        ]);
        Yii::$app?->trigger(Application::EVENT_AFTER_REQUEST);
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $attempts = [];
        $queue->on(Queue::EVENT_AFTER_ERROR, static function (ExecEvent $event) use (&$attempts): void {
            $attempts[] = $event->attempt;
        });
        $queue->on(Queue::EVENT_WORKER_LOOP, static function (WorkerEvent $event) use ($producer, $job, &$attempts): void {
            static $iteration = 0;
            // Let the consumer subscribe before publishing the job.
            if (++$iteration === 2) {
                $producer->push($job);
            } elseif (count($attempts) >= 2 || $iteration > 5) {
                $event->exitCode = 0;
            }
        });
        try {
            $this->createCommand($queue)->runAction('listen', [1]);
        } finally {
            Yii::$app?->trigger(Application::EVENT_AFTER_REQUEST);
        }

        $this->assertSame([1, 2], $attempts);
        $this->assertSame('aa', file_get_contents($job->getFileName()));
    }

    public function testRunRedeliversMessageWithoutId(): void
    {
        $message = new StompMessage('payload');
        $message->setRedelivered(true);
        $consumer = $this->createMock(Consumer::class);
        $consumer->expects($this->exactly(2))->method('receiveNoWait')->willReturn($message, null);
        $consumer->expects($this->once())->method('acknowledge')->with($message);

        $producer = $this->createMock(Producer::class);
        $producer->expects($this->once())->method('send')->with(
            $this->anything(),
            $this->callback(static fn (StompMessage $retry): bool =>
                $retry->getBody() === 'payload'
                && $retry->getMessageId() !== null
                && $retry->getProperty(Queue::ATTEMPT) === 2)
        );

        $context = $this->getMockBuilder(StompContext::class)
            ->setConstructorArgs([$this->createStub(BufferedStompClient::class), ExtensionType::ACTIVEMQ])
            ->onlyMethods(['createConsumer', 'createProducer'])
            ->getMock();
        $context->expects($this->once())->method('createConsumer')->willReturn($consumer);
        $context->expects($this->once())->method('createProducer')->willReturn($producer);

        $queue = $this->createPartialMock(Queue::class, ['open']);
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
