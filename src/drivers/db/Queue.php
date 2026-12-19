<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\db;

use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\db\Connection;
use yii\db\Query;
use yii\di\Instance;
use yii\mutex\Mutex;
use yii\queue\cli\Queue as CliQueue;
use yii\queue\interfaces\StatisticsInterface;
use yii\queue\interfaces\StatisticsProviderInterface;

/**
 * Db Queue.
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
    public Connection|string|array $db = 'db';
    /**
     * @var Mutex|array<string, mixed>|string
     */
    public Mutex|string|array $mutex = 'mutex';
    /**
     * @var int timeout
     */
    public int $mutexTimeout = 3;
    /**
     * @var string table name
     */
    public string $tableName = '{{%queue}}';
    /**
     * @var string
     */
    public string $channel = 'queue';
    /**
     * @var bool ability to delete released messages from table
     */
    public bool $deleteReleased = true;
    /**
     * @var string command class name
     */
    public string $commandClass = Command::class;

    protected int $reserveTime = 0;

    /**
     * @inheritdoc
     */
    #[\Override]
    public function init(): void
    {
        parent::init();
        $this->resolveConnection();
        $this->getMutex();
    }

    /**
     * Listens queue and runs each job.
     *
     * @param bool $repeat whether to continue listening when queue is empty.
     * @param int<0, max> $timeout number of seconds to sleep before next iteration.
     * @return null|int exit code.
     * @internal for worker command only
     * @since 2.0.2
     */
    public function run(bool $repeat, int $timeout = 0)
    {
        return $this->runWorker(function (callable $canContinue) use ($repeat, $timeout) {
            while ($canContinue()) {
                if ($payload = $this->reserve()) {
                    if (
                        $this->handleMessage(
                            $payload['id'],
                            $payload['job'],
                            (int) $payload['ttr'],
                            (int) $payload['attempt']
                        )
                    ) {
                        $this->release($payload);
                    }
                } elseif (!$repeat) {
                    break;
                } elseif ($timeout) {
                    sleep($timeout);
                }
            }
        });
    }

    /**
     * @inheritdoc
     */
    public function status(int|string $id): int
    {
        $payload = (new Query())
            ->from($this->tableName)
            ->where(['id' => $id])
            ->one($this->resolveConnection());

        if (!$payload) {
            if ($this->deleteReleased) {
                return self::STATUS_DONE;
            }

            throw new InvalidArgumentException("Unknown message ID: $id.");
        }

        if (!isset($payload['reserved_at'])) {
            return self::STATUS_WAITING;
        }

        if (!isset($payload['done_at'])) {
            return self::STATUS_RESERVED;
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
        $this->resolveConnection()->createCommand()
            ->delete($this->tableName, ['channel' => $this->channel])
            ->execute();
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
        return (bool) $this->resolveConnection()->createCommand()
            ->delete($this->tableName, ['channel' => $this->channel, 'id' => $id])
            ->execute();
    }

    /**
     * @inheritdoc
     */
    protected function pushMessage(string $payload, int $ttr, int $delay, mixed $priority): int|string|null
    {
        $db = $this->resolveConnection();
        $db->createCommand()->insert($this->tableName, [
            'channel' => $this->channel,
            'job' => $payload,
            'pushed_at' => time(),
            'ttr' => $ttr,
            'delay' => $delay,
            'priority' => $priority ?: 1024,
        ])->execute();
        $tableSchema = $db->getTableSchema($this->tableName);
        if (null === $tableSchema) {
            return null;
        }
        return $db->getLastInsertID($tableSchema->sequenceName ?? '');
    }

    /**
     * Takes one message from waiting list and reserves it for handling.
     *
     * @return array{id: int|string, job: string, ttr: int|string, attempt: int}|false
     * @throws Exception in case it hasn't waited the lock
     */
    protected function reserve(): bool|array
    {
        $db = $this->resolveConnection();
        return $db->useMaster(function () use ($db) {
            $mutex = $this->getMutex();
            if (!$mutex->acquire(__CLASS__ . $this->channel, $this->mutexTimeout)) {
                throw new Exception('Has not waited the lock.');
            }

            try {
                $this->moveExpired();

                // Reserve one message
                $payload = (new Query())
                    ->from($this->tableName)
                    ->andWhere(['channel' => $this->channel, 'reserved_at' => null])
                    ->andWhere('[[pushed_at]] <= :time - [[delay]]', [':time' => time()])
                    ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])
                    ->limit(1)
                    ->one($db);
                if (is_array($payload)) {
                    // PostgreSQL may return the job as a stream.
                    if (is_resource($payload['job'])) {
                        $job = stream_get_contents($payload['job']);
                        if ($job === false) {
                            throw new Exception('Unable to read the reserved job payload.');
                        }
                        $payload['job'] = $job;
                    }

                    $payload['reserved_at'] = time();
                    $payload['attempt'] = (int) $payload['attempt'] + 1;
                    $db->createCommand()->update($this->tableName, [
                        'reserved_at' => $payload['reserved_at'],
                        'attempt' => $payload['attempt'],
                    ], [
                        'id' => $payload['id'],
                    ])->execute();
                }
            } finally {
                $mutex->release(__CLASS__ . $this->channel);
            }

            /** @var array{id: int|string, job: string, ttr: int|string, attempt: int}|false $payload */
            return $payload;
        });
    }

    /**
     * @param array{id: int|string} $payload
     */
    protected function release(array $payload): void
    {
        if ($this->deleteReleased) {
            $this->resolveConnection()->createCommand()->delete(
                $this->tableName,
                ['id' => $payload['id']]
            )->execute();
        } else {
            $this->resolveConnection()->createCommand()->update(
                $this->tableName,
                ['done_at' => time()],
                ['id' => $payload['id']]
            )->execute();
        }
    }

    /**
     * Moves expired messages into waiting list.
     */
    protected function moveExpired(): void
    {
        if ($this->reserveTime !== time()) {
            $this->reserveTime = time();
            $this->resolveConnection()->createCommand()->update(
                $this->tableName,
                ['reserved_at' => null],
                // `reserved_at IS NOT NULL` forces db to use index on column,
                // otherwise a full scan of the table will be performed
                '[[reserved_at]] is not null and [[reserved_at]] < :time - [[ttr]] and [[done_at]] is null',
                [':time' => $this->reserveTime]
            )->execute();
        }
    }

    /** @internal */
    public function resolveConnection(): Connection
    {
        if (!$this->db instanceof Connection) {
            $this->db = Instance::ensure($this->db, Connection::class);
        }

        return $this->db;
    }

    private function getMutex(): Mutex
    {
        if (!$this->mutex instanceof Mutex) {
            $this->mutex = Instance::ensure($this->mutex, Mutex::class);
        }

        return $this->mutex;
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
