<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\file;

use RuntimeException;
use Yii;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\base\NotSupportedException;
use yii\helpers\FileHelper;
use yii\queue\cli\Queue as CliQueue;
use yii\queue\interfaces\StatisticsInterface;
use yii\queue\interfaces\StatisticsProviderInterface;

/**
 * File Queue.
 *
 * @property-read StatisticsProvider $statisticsProvider
 *
 * @phpstan-type IndexData array{
 *     lastId?: int,
 *     waiting?: array<int, array{int, int, int}>,
 *     delayed?: array<int, array{int, int, int}>,
 *     reserved?: array<string, array{int, int, int, int}>
 * }
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
class Queue extends CliQueue implements StatisticsProviderInterface
{
    /**
     * @var string
     */
    public string $path = '@runtime/queue';
    /**
     * @var int
     */
    public int $dirMode = 0755;
    /**
     * @var int|null
     */
    public ?int $fileMode = null;
    /**
     * @var callable
     */
    public $indexSerializer = 'serialize';
    /**
     * @var callable
     */
    public $indexDeserializer = 'unserialize';
    /**
     * @var string
     */
    public string $commandClass = Command::class;

    /**
     * @inheritdoc
     */
    #[\Override]
    public function init(): void
    {
        parent::init();
        $this->path = Yii::getAlias($this->path);
        if (!is_dir($this->path)) {
            FileHelper::createDirectory($this->path, $this->dirMode);
        }
    }

    /**
     * Listens queue and runs each job.
     *
     * @param bool $repeat whether to continue listening when queue is empty.
     * @param int<0, max> $timeout number of seconds to sleep before next iteration.
     * @return null|int exit code.
     * @internal for worker command only.
     * @since 2.0.2
     */
    public function run(bool $repeat, int $timeout = 0): ?int
    {
        return $this->runWorker(function (callable $canContinue) use ($repeat, $timeout) {
            while ($canContinue()) {
                if (($payload = $this->reserve()) !== null) {
                    [$id, $message, $ttr, $attempt] = $payload;
                    if ($this->handleMessage($id, $message, $ttr, $attempt)) {
                        $this->delete($payload);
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
    public function status($id): int
    {
        $jobId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_numeric($id) || $jobId === false) {
            throw new InvalidArgumentException("Unknown message ID: $id.");
        }

        $data = $this->readIndex();
        if (isset($data['reserved']["job$jobId"])) {
            return self::STATUS_RESERVED;
        }
        foreach (['waiting', 'delayed'] as $state) {
            foreach ($data[$state] ?? [] as $job) {
                if ($job[0] === $jobId) {
                    return self::STATUS_WAITING;
                }
            }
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
        $this->touchIndex(function (array &$data) {
            $lastId = isset($data['lastId']) ? (int) $data['lastId'] : 0;
            $data = [
                'lastId' => $lastId,
                'waiting' => [],
                'delayed' => [],
                'reserved' => [],
            ];
            $files = glob("$this->path/job*.data");
            if ($files === false) {
                throw new RuntimeException("Unable to list job files in: $this->path");
            }
            foreach ($files as $fileName) {
                unlink($fileName);
            }
        });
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
        $removed = false;
        $this->touchIndex(function (array &$data) use ($id, &$removed) {
            if (!empty($data['waiting'])) {
                foreach ($data['waiting'] as $key => $payload) {
                    if ($payload[0] === $id) {
                        unset($data['waiting'][$key]);
                        $removed = true;
                        break;
                    }
                }
            }
            if (!$removed && !empty($data['delayed'])) {
                foreach ($data['delayed'] as $key => $payload) {
                    if ($payload[0] === $id) {
                        unset($data['delayed'][$key]);
                        $removed = true;
                        break;
                    }
                }
            }
            if (!$removed && !empty($data['reserved'])) {
                foreach ($data['reserved'] as $key => $payload) {
                    if ($payload[0] === $id) {
                        unset($data['reserved'][$key]);
                        $removed = true;
                        break;
                    }
                }
            }
            if ($removed && file_exists("$this->path/job$id.data")) {
                unlink("$this->path/job$id.data");
            }
        });

        return $removed;
    }

    /**
     * Reserves message for execute.
     *
     * @return array{int, string, int, int}|null payload
     */
    protected function reserve(): ?array
    {
        while (($candidate = $this->nextJob($this->readIndex())) !== null) {
            [$id] = $candidate;
            $fileName = "$this->path/job$id.data";
            $message = is_file($fileName) ? @file_get_contents($fileName) : false;

            // Another worker may have reserved or removed the job while we read it.
            $payload = $this->touchIndex(function (array &$data) use ($candidate, $message, $fileName): ?array {
                if ($this->nextJob($data) !== $candidate) {
                    return null;
                }
                if ($message === false) {
                    throw new RuntimeException("Unable to read job file: $fileName");
                }

                [$id, $ttr, $attempt, $source] = $candidate;
                if ($source !== 'reserved' && isset($data[$source])) {
                    array_shift($data[$source]);
                }
                $data['reserved']["job$id"] = [$id, $ttr, $attempt, time()];
                return [$id, $message, $ttr, $attempt];
            });
            if ($payload !== null) {
                return $payload;
            }
        }

        return null;
    }

    /**
     * @param IndexData $data
     * @return array{int, int, int, 'reserved'|'delayed'|'waiting'}|null
     */
    private function nextJob(array $data): ?array
    {
        $now = time();
        foreach ($data['reserved'] ?? [] as [$id, $ttr, $attempt, $reservedAt]) {
            if ($reservedAt + $ttr < $now) {
                return [$id, $ttr, $attempt + 1, 'reserved'];
            }
        }

        if (!empty($data['delayed'])) {
            [$id, $ttr, $readyAt] = $data['delayed'][array_key_first($data['delayed'])];
            if ($readyAt <= $now) {
                return [$id, $ttr, 1, 'delayed'];
            }
        }
        if (!empty($data['waiting'])) {
            [$id, $ttr] = $data['waiting'][array_key_first($data['waiting'])];
            return [$id, $ttr, 1, 'waiting'];
        }

        return null;
    }

    /**
     * Deletes reserved message.
     *
     * @param array{int, string, int, int} $payload
     */
    protected function delete(array $payload): void
    {
        $id = $payload[0];
        $removed = false;
        $this->touchIndex(function (array &$data) use ($id, &$removed) {
            if (empty($data['reserved'])) {
                return;
            }
            foreach ($data['reserved'] as $key => $payload) {
                if ($payload[0] === $id) {
                    unset($data['reserved'][$key]);
                    $removed = true;
                    break;
                }
            }
        });
        if ($removed) {
            unlink("$this->path/job$id.data");
        }
    }

    /**
     * @inheritdoc
     */
    protected function pushMessage(string $payload, int $ttr, int $delay, mixed $priority): int|string|null
    {
        if ($priority !== null) {
            throw new NotSupportedException('Job priority is not supported in the driver.');
        }
        return $this->touchIndex(function (array &$data) use ($payload, $ttr, $delay): int {
            if (!isset($data['lastId'])) {
                $data['lastId'] = 0;
            }
            $id = ++$data['lastId'];
            $fileName = "$this->path/job$id.data";
            file_put_contents($fileName, $payload);
            if ($this->fileMode !== null) {
                chmod($fileName, $this->fileMode);
            }
            if (!$delay) {
                $data['waiting'][] = [$id, $ttr, 0];
            } else {
                $data['delayed'][] = [$id, $ttr, time() + $delay];
                usort($data['delayed'], static fn (array $a, array $b): int =>
                    ($a[2] <=> $b[2]) ?: ($a[0] <=> $b[0]));
            }
            return $id;
        });
    }

    /**
     * @internal
     * @return IndexData
     */
    public function readIndex(): array
    {
        if (!file_exists("$this->path/index.data")) {
            return [];
        }

        return $this->touchIndex(static fn (array $data): array => $data, true);
    }

    /**
     * @template T
     * @param callable(IndexData&): T $callback
     * @return T
     * @throws InvalidConfigException
     */
    private function touchIndex(callable $callback, bool $readOnly = false): mixed
    {
        $fileName = "$this->path/index.data";
        $isNew = !file_exists($fileName);
        $file = is_dir($fileName) ? false : @fopen($fileName, $readOnly ? 'rb' : 'c+b');
        if ($file === false) {
            throw new InvalidConfigException("Unable to open index file: $fileName");
        }
        try {
            if (!@flock($file, $readOnly ? LOCK_SH : LOCK_EX)) {
                throw new InvalidConfigException("Unable to flock index file: $fileName");
            }
            if ($isNew && $this->fileMode !== null) {
                chmod($fileName, $this->fileMode);
            }
            $content = @stream_get_contents($file);
            if ($content === false) {
                throw new RuntimeException("Unable to read index file: $fileName");
            }
            $data = $content === '' ? [] : call_user_func($this->indexDeserializer, $content);
            $result = $callback($data);
            if ($readOnly) {
                return $result;
            }

            /** @var string $newContent */
            $newContent = call_user_func($this->indexSerializer, $data);
            if ($newContent !== $content) {
                ftruncate($file, 0);
                rewind($file);
                fwrite($file, $newContent);
                fflush($file);
            }

            return $result;
        } finally {
            fclose($file);
        }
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
