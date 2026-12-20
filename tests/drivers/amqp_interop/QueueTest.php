<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\amqp_interop;

use Enqueue\AmqpBunny\AmqpContext as BunnyContext;
use Enqueue\AmqpExt\AmqpContext as ExtContext;
use Enqueue\AmqpLib\AmqpContext;
use Interop\Amqp\AmqpConsumer;
use Interop\Amqp\AmqpMessage;
use Interop\Amqp\Impl\AmqpMessage as InteropAmqpMessage;
use Interop\Amqp\AmqpQueue;
use Interop\Queue\Context;
use Interop\Queue\Producer;
use Interop\Queue\SubscriptionConsumer;
use LogicException;
use ReflectionProperty;
use tests\app\PriorityJob;
use tests\app\RetryJob;
use Yii;
use yii\base\Application;
use yii\base\NotSupportedException;
use yii\queue\amqp_interop\Queue;

/**
 * AMQP Queue Test.
 *
 * @author Maksym Kotliar <kotlyar.maksim@gmail.com>
 */
final class QueueTest extends AmqpTestCase
{
    /**
     * Test working setter routing key
     */
    public function testNativeSettingRoutingKey(): void
    {
        $this->exchangeName = null;
        $this->queueName = null;

        $this->assertNotNull(Yii::$app);
        $uniqRoutingKey = Yii::$app->security->generateRandomString(12);
        $message = new InteropAmqpMessage();
        $message->setRoutingKey($uniqRoutingKey);

        $this->assertSame($uniqRoutingKey, $message->getRoutingKey());
    }

    public function testDriverContexts(): void
    {
        foreach ([Queue::ENQUEUE_AMQP_EXT => ExtContext::class, Queue::ENQUEUE_AMQP_BUNNY => BunnyContext::class] as $driver => $class) {
            $queue = clone $this->getQueue(true);
            $queue->driver = $driver;
            $queue->lazy = true;
            $this->assertInstanceOf($class, $queue->getContext());
        }
    }

    public function testUnsupportedDriver(): void
    {
        $queue = new Queue(['driver' => 'unknown']);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The given driver "unknown" is not supported');
        $queue->getContext();
    }

    public function testInvalidContext(): void
    {
        $queue = clone $this->getQueue(true);
        (new ReflectionProperty(Queue::class, 'context'))->setValue($queue, $this->createStub(Context::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Connection did not provide an AMQP context.');
        $queue->getContext();
    }

    public function testAfterRequestClosesContext(): void
    {
        $queue = $this->getQueue(true);
        $context = $this->createMock(AmqpContext::class);
        $context->expects($this->once())->method('close');
        (new ReflectionProperty(Queue::class, 'context'))->setValue($queue, $context);

        Yii::$app?->trigger(Application::EVENT_AFTER_REQUEST);

        $this->assertNotSame($context, $queue->getContext());
    }

    public function testStatusIsNotSupported(): void
    {
        $this->expectException(NotSupportedException::class);
        $this->getQueue()->status('id');
    }

    public function testListenerAcknowledgesAndRetriesMessages(): void
    {
        $messages = [];
        foreach (['done', 'failed', 'redelivered'] as $id) {
            $message = new InteropAmqpMessage($id, [Queue::TTR => 30, Queue::ATTEMPT => 2]);
            $message->setMessageId($id);
            $message->setRedelivered($id === 'redelivered');
            $messages[] = $message;
        }

        $acknowledged = [];
        $consumer = $this->createMock(AmqpConsumer::class);
        $consumer->expects($this->exactly(count($messages)))->method('acknowledge')
            ->willReturnCallback(static function (AmqpMessage $message) use (&$acknowledged): void {
                $acknowledged[] = $message;
            });
        $subscription = $this->createMock(SubscriptionConsumer::class);
        $subscription->expects($this->once())->method('subscribe')->with($consumer, $this->isCallable())
            ->willReturnCallback(static function (AmqpConsumer $consumer, callable $callback) use ($messages): void {
                foreach ($messages as $message) {
                    $callback($message, $consumer);
                }
            });
        $subscription->expects($this->once())->method('consume');

        $retried = [];
        $producer = $this->createMock(Producer::class);
        $producer->expects($this->exactly(2))->method('send')->willReturnCallback(
            function (AmqpQueue $destination, AmqpMessage $message) use (&$retried): void {
                $this->assertSame('retry-test', $destination->getQueueName());
                $this->assertFalse($message->isRedelivered());
                $this->assertSame(3, $message->getProperty(Queue::ATTEMPT));
                $this->assertSame(30, $message->getProperty(Queue::TTR));
                $retried[] = $message->getBody();
            }
        );
        $context = $this->createPartialMock(AmqpContext::class, ['createConsumer', 'createSubscriptionConsumer', 'createProducer']);
        $context->expects($this->once())->method('createConsumer')->willReturn($consumer);
        $context->expects($this->once())->method('createSubscriptionConsumer')->willReturn($subscription);
        $context->expects($this->exactly(2))->method('createProducer')->willReturn($producer);

        $queue = $this->createPartialMock(Queue::class, ['open', 'setupBroker', 'getContext']);
        $queue->expects($this->atLeastOnce())->method('getContext')->willReturn($context);
        $queue->queueName = 'retry-test';
        $handled = [];
        $queue->messageHandler = static function (string $id, string $body, int $ttr, int $attempt) use (&$handled): bool {
            $handled[] = [$id, $body, $ttr, $attempt];
            return $id === 'done';
        };
        $queue->listen();

        $this->assertSame($messages, $acknowledged);
        $this->assertSame([['done', 'done', 30, 2], ['failed', 'failed', 30, 2]], $handled);
        $this->assertSame(['failed', 'redelivered'], $retried);
    }

    public function testListen(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen']);
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);

        $this->assertSimpleJobDone($job);
    }

    public function testLater(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen']);
        $job = $this->createSimpleJob();
        $pushedAt = time();
        $this->getQueue()->delay(2)->push($job);

        $this->assertSimpleJobLaterDone($job, 2, $pushedAt);
    }

    public function testRetry(): void
    {
        $this->startProcess(['php', 'yii', 'queue/listen']);
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $this->getQueue()->push($job);
        sleep(6);

        $this->assertFileExists($job->getFileName());
        $this->assertEquals('aa', file_get_contents($job->getFileName()));
    }

    public function testPriority(): void
    {
        $queue = $this->getQueue(true);
        $queue->queueName = $queue->exchangeName = 'priority-' . bin2hex(random_bytes(8));
        $context = $queue->getContext();
        $destination = $context->createQueue($queue->queueName);

        try {
            $ids = [];
            foreach ([1 => 3, 5 => 1, 3 => 2, 4 => 2, 2 => 3] as $number => $priority) {
                $ids[$number] = $queue->priority($priority)->push(new PriorityJob(['number' => $number]));
            }

            $consumer = $context->createConsumer($destination);
            foreach ([1, 2, 3, 4, 5] as $number) {
                $message = $consumer->receive(5000);
                $this->assertNotNull($message, "Timed out waiting for job $number.");
                $this->assertSame($ids[$number], $message->getMessageId());
                $consumer->acknowledge($message);
            }
        } finally {
            $context->deleteQueue($destination);
            $context->deleteTopic($context->createTopic($queue->exchangeName));
        }
    }

    /**
     * @requires extension pcntl
     */
    public function testSignals(): void
    {
        $signals = [
            1 => 129, // SIGHUP
            2 => 130, // SIGINT
            3 => 131, // SIGQUIT
            15 => 143, // SIGTERM
        ];

        foreach ($signals as $signal => $exitCode) {
            $process = $this->startProcess(['php', 'yii', 'queue/listen']);
            $this->assertTrue($process->isRunning());
            $process->signal($signal);
            $process->wait();
            $this->assertFalse($process->isRunning());
            $this->assertEquals($exitCode, $process->getExitCode());
        }
    }

    /**
     * Sending a message to a queue using RoutingKey
     */
    public function testSendMessageWithRoutingKey(): void
    {
        $this->queueName = 'routing-key';
        $this->exchangeName = 'routing-key';
        $this->assertNotNull(Yii::$app);
        $this->routingKey = Yii::$app->security->generateRandomString(10);

        $receivedRoutingKey = null;

        $queue = $this->getQueue(true);
        $queue->exchangeName = $this->exchangeName;
        $queue->queueName = $this->queueName;
        $queue->routingKey = $this->routingKey;
        $queue->push($this->createSimpleJob());

        $context = $this->getAMQPContext();
        $consumer = $context->createConsumer(
            $context->createQueue($this->queueName)
        );
        $callback = function (AmqpMessage $message, AmqpConsumer $consumer) use (&$receivedRoutingKey) {
            $receivedRoutingKey = $message->getRoutingKey();
            $consumer->acknowledge($message);
            return true;
        };
        $subscriptionConsumer = $context->createSubscriptionConsumer();
        $subscriptionConsumer->subscribe($consumer, $callback);
        $subscriptionConsumer->consume(1000);

        $this->assertSame($this->routingKey, $receivedRoutingKey);
    }

    /**
     * Test push message with headers
     * @return void
     */
    public function testPushMessageWithHeaders(): void
    {
        $this->queueName = 'message-headers';
        $this->exchangeName = 'message-headers';

        $actualHeaders = [];
        $messageHeaders = [
            'header-1' => 'header-value-1',
            'header-2' => 'header-value-2',
        ];

        $queue = $this->getQueue(true);
        $queue->exchangeName = $this->exchangeName;
        $queue->queueName = $this->queueName;
        $queue->setMessageHeaders = $messageHeaders;
        $queue->push($this->createSimpleJob());

        $context = $this->getAMQPContext();
        $consumer = $context->createConsumer(
            $context->createQueue($this->queueName)
        );
        $callback = function (AmqpMessage $message, AmqpConsumer $consumer) use (&$actualHeaders) {
            /**
             * This not mistake. In original package this function mixed up
             * getHeaders() => getProperties()
             */
            $actualHeaders = $message->getProperties();
            $consumer->acknowledge($message);
            return true;
        };
        $subscriptionConsumer = $context->createSubscriptionConsumer();
        $subscriptionConsumer->subscribe($consumer, $callback);
        $subscriptionConsumer->consume(1000);


        $expectedHeaders = array_merge(
            $messageHeaders,
            [
                Queue::ATTEMPT => 1,
                Queue::TTR => 300,
            ]
        );
        $this->assertEquals($expectedHeaders, $actualHeaders);
    }
}
