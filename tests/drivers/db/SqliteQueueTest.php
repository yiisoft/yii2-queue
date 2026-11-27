<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\db;

use yii\mutex\FileMutex;
use yii\queue\db\Queue;

/**
 * Sqlite Queue Test.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
final class SqliteQueueTest extends TestCase
{
    public function testResolvesReconfiguredDbAndMutex(): void
    {
        $queue = $this->getQueue();
        $queue->db = 'sqlite';
        $queue->mutex = FileMutex::class;

        $job = $this->createSimpleJob();
        $queue->push($job);
        $this->assertSame(1, $queue->getStatisticsProvider()->getWaitingCount());

        $queue->run(false);
        $this->assertFileExists($job->getFileName());
    }

    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('sqliteQueue', Queue::class);
    }
}
