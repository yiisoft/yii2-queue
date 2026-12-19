<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\redis;

use yii\base\InvalidArgumentException;
use yii\base\NotSupportedException;
use yii\di\Instance;
use yii\queue\cli\Queue as CliQueue;
use yii\queue\interfaces\StatisticsInterface;
use yii\queue\interfaces\StatisticsProviderInterface;
use yii\redis\Connection;

/**
 * Redis Queue.
 *
 * @property-read StatisticsProvider $statisticsProvider
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
class Queue extends CliQueue implements StatisticsProviderInterface
{
    /**
     * @var Connection|array<string, mixed>|string
     */
    public Connection|string|array $redis = 'redis';
    /**
     * @var string
     */
    public string $channel = 'queue';
    /**
     * @var string command class name
     */
    public string $commandClass = Command::class;

    /**
     * @inheritdoc
     */
    #[\Override]
    public function init(): void
    {
        parent::init();
        $this->resolveConnection();
    }

    /** @internal */
    public function resolveConnection(): Connection
    {
        if (!$this->redis instanceof Connection) {
            $this->redis = Instance::ensure($this->redis, Connection::class);
        }

        return $this->redis;
    }

    /**
     * Listens queue and runs each job.
     *
     * @param bool $repeat whether to continue listening when queue is empty.
     * @param int $timeout number of seconds to wait for next message.
     * @return null|int exit code.
     * @internal for worker command only.
     * @since 2.0.2
     */
    public function run(bool $repeat, int $timeout = 0): ?int
    {
        return $this->runWorker(function (callable $canContinue) use ($repeat, $timeout) {
            while ($canContinue()) {
                if (($payload = $this->reserve($timeout)) !== null) {
                    [$id, $message, $ttr, $attempt] = $payload;
                    if ($this->handleMessage($id, $message, (int)$ttr, (int)$attempt)) {
                        $this->delete($id);
                    }
                } elseif (!$repeat) {
                    break;
                }
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function status($id): int
    {
        if (!is_numeric($id) || $id <= 0) {
            throw new InvalidArgumentException("Unknown message ID: $id.");
        }

        $redis = $this->resolveConnection();
        if ($redis->hexists("$this->channel.attempts", $id)) {
            return self::STATUS_RESERVED;
        }

        if ($redis->hexists("$this->channel.messages", $id)) {
            return self::STATUS_WAITING;
        }

        return self::STATUS_DONE;
    }

    /**
     * Clears the queue.
     *
     * @since 2.0.1
     */
    public function clear(): void
    {
        $redis = $this->resolveConnection();
        while (!$redis->set("$this->channel.moving_lock", true, 'NX')) {
            usleep(10000);
        }
        $redis->executeCommand('DEL', $redis->keys("$this->channel.*"));
    }

    /**
     * Removes a job by ID.
     *
     * @param int $id of a job
     * @return bool
     * @since 2.0.1
     */
    public function remove(int $id): bool
    {
        $redis = $this->resolveConnection();
        while (!$redis->set("$this->channel.moving_lock", true, 'NX', 'EX', 1)) {
            usleep(10000);
        }
        if ($redis->hdel("$this->channel.messages", $id)) {
            $redis->zrem("$this->channel.delayed", $id);
            $redis->zrem("$this->channel.reserved", $id);
            $redis->lrem("$this->channel.waiting", 0, $id);
            $redis->hdel("$this->channel.attempts", $id);

            return true;
        }

        return false;
    }

    /**
     * @param int $timeout timeout
     * @return array{int|string, string, string, int|string}|null payload
     */
    protected function reserve(int $timeout): ?array
    {
        $redis = $this->resolveConnection();
        // Moves delayed and reserved jobs into waiting list with lock for one second
        if ($redis->set("$this->channel.moving_lock", true, 'NX', 'EX', 1)) {
            $this->moveExpired("$this->channel.delayed");
            $this->moveExpired("$this->channel.reserved");
        }

        // Find a new waiting message
        $id = null;
        if (!$timeout) {
            $id = $redis->rpop("$this->channel.waiting");
        } elseif ($result = $redis->brpop("$this->channel.waiting", $timeout)) {
            /** @var array{string, string} $result */
            $id = $result[1];
        }
        if (!$id) {
            return null;
        }

        $payload = $redis->hget("$this->channel.messages", $id);
        if (null === $payload) {
            return null;
        }

        /**
         * @var string $payload
         */
        [$ttr, $message] = explode(';', $payload, 2);
        $redis->zadd("$this->channel.reserved", time() + (int)$ttr, $id);
        $attempt = $redis->hincrby("$this->channel.attempts", $id, 1);

        return [$id, $message, $ttr, $attempt];
    }

    /**
     * @param string $from
     */
    protected function moveExpired(string $from): void
    {
        $redis = $this->resolveConnection();
        $now = time();
        if ($expired = $redis->zrevrangebyscore($from, $now, '-inf')) {
            foreach ($expired as $id) {
                $redis->rpush("$this->channel.waiting", $id);
            }
            $redis->zremrangebyscore($from, '-inf', $now);
        }
    }

    /**
     * Deletes message by ID.
     *
     * @param int|string $id of a message
     */
    protected function delete(int|string $id): void
    {
        $redis = $this->resolveConnection();
        $redis->zrem("$this->channel.reserved", $id);
        $redis->hdel("$this->channel.attempts", $id);
        $redis->hdel("$this->channel.messages", $id);
    }

    /**
     * @inheritdoc
     */
    protected function pushMessage(string $payload, int $ttr, int $delay, mixed $priority): int|string|null
    {
        if ($priority !== null) {
            throw new NotSupportedException('Job priority is not supported in the driver.');
        }

        $redis = $this->resolveConnection();
        /** @var string|int $id */
        $id = $redis->incr("$this->channel.message_id");
        $redis->hset("$this->channel.messages", $id, "$ttr;$payload");
        if (!$delay) {
            $redis->lpush("$this->channel.waiting", $id);
        } else {
            $redis->zadd("$this->channel.delayed", time() + $delay, $id);
        }

        return $id;
    }

    private StatisticsProvider $_statisticsProvider;

    /**
     * @return StatisticsProvider
     */
    #[\Override]
    public function getStatisticsProvider(): StatisticsInterface
    {
        if (!isset($this->_statisticsProvider)) {
            $this->_statisticsProvider = new StatisticsProvider($this);
        }
        return $this->_statisticsProvider;
    }
}
