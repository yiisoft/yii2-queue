<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\db;

use Yii;
use yii\db\Connection;
use yii\db\Query;
use yii\mutex\FileMutex;
use yii\mutex\Mutex;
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
        $queue = new Queue([
            'db' => new Connection(['dsn' => 'sqlite::memory:']),
            'mutex' => FileMutex::class,
            'channel' => 'sqlite-reconfigured',
        ]);
        $db = $this->getQueue()->resolveConnection();
        $mutex = $this->createMock(Mutex::class);
        $mutex->expects($this->atLeastOnce())->method('acquire')->willReturn(true);
        $mutex->expects($this->atLeastOnce())->method('release')->willReturn(true);

        $mutexId = 'sqlite-reconfigured-mutex';
        Yii::$container->setSingleton($mutexId, $mutex);
        try {
            $queue->db = 'sqlite';
            $queue->mutex = $mutexId;

            $job = $this->createSimpleJob();
            $id = $queue->push($job);
            $this->assertNotNull($id);
            $this->assertTrue((new Query())->from($queue->tableName)->where([
                'channel' => $queue->channel,
                'id' => $id,
            ])->exists($db));
            $this->assertSame(1, $queue->getStatisticsProvider()->getWaitingCount());

            $queue->run(false);
            $this->assertFileExists($job->getFileName());
        } finally {
            Yii::$container->clear($mutexId);
        }
    }

    protected function getQueue(): Queue
    {
        return $this->getQueueComponent('sqliteQueue', Queue::class);
    }
}
