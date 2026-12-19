<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\drivers\db;

use tests\app\PriorityJob;
use tests\app\RetryJob;
use tests\drivers\CliTestCase;
use yii\db\Query;
use yii\queue\db\Queue;

/**
 * Db Queue Test Case.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
abstract class TestCase extends CliTestCase
{
    abstract protected function getQueue(): Queue;

    public function testRun(): void
    {
        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);
        $this->runProcess(['php', 'yii', 'queue/run']);

        $this->assertSimpleJobDone($job);
    }

    public function testStatus(): void
    {
        $job = $this->createSimpleJob();
        $id = $this->getQueue()->push($job);
        $this->assertNotNull($id);
        $isWaiting = $this->getQueue()->isWaiting($id);
        $this->runProcess(['php', 'yii', 'queue/run']);
        $isDone = $this->getQueue()->isDone($id);

        $this->assertTrue($isWaiting);
        $this->assertTrue($isDone);
    }

    public function testPriority(): void
    {
        $this->getQueue()->priority(100)->push(new PriorityJob(['number' => 1]));
        $this->getQueue()->priority(300)->push(new PriorityJob(['number' => 5]));
        $this->getQueue()->priority(200)->push(new PriorityJob(['number' => 3]));
        $this->getQueue()->priority(200)->push(new PriorityJob(['number' => 4]));
        $this->getQueue()->priority(100)->push(new PriorityJob(['number' => 2]));
        $this->runProcess(['php', 'yii', 'queue/run']);

        $this->assertEquals('12345', file_get_contents(PriorityJob::getFileName()));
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
        $this->startProcess(['php', 'yii', 'queue/listen', '1']);
        $job = new RetryJob(['uid' => uniqid('', true)]);
        $this->getQueue()->push($job);
        sleep(6);

        $this->assertFileExists($job->getFileName());
        $this->assertEquals('aa', file_get_contents($job->getFileName()));
    }

    public function testClear(): void
    {
        $this->getQueue()->push($this->createSimpleJob());
        $this->runProcess(['php', 'yii', 'queue/clear', '--interactive=0']);
        $actual = (new Query())
            ->from($this->getQueue()->tableName)
            ->where(['channel' => $this->getQueue()->channel])
            ->count('*', $this->getQueue()->resolveConnection());

        $this->assertEquals(0, $actual);
    }

    public function testRemove(): void
    {
        $id = $this->getQueue()->push($this->createSimpleJob());
        $this->runProcess(['php', 'yii', 'queue/remove', $id]);
        $actual = (new Query())
            ->from($this->getQueue()->tableName)
            ->where(['channel' => $this->getQueue()->channel, 'id' => $id])
            ->count('*', $this->getQueue()->resolveConnection());

        $this->assertEquals(0, $actual);
    }

    public function testWaitingCount(): void
    {
        $this->getQueue()->push($this->createSimpleJob());

        $this->assertEquals(1, $this->getQueue()->getStatisticsProvider()->getWaitingCount());
    }

    public function testDelayedCount(): void
    {
        $this->getQueue()->delay(5)->push($this->createSimpleJob());

        $this->assertEquals(1, $this->getQueue()->getStatisticsProvider()->getDelayedCount());
    }

    public function testReservedCount(): void
    {
        $this->getQueue()->messageHandler = function () {
            $this->assertEquals(1, $this->getQueue()->getStatisticsProvider()->getReservedCount());
            return true;
        };

        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);
        $this->getQueue()->run(false);
    }

    public function testDoneCount(): void
    {
        $this->getQueue()->messageHandler = static function () {
            return true;
        };

        $job = $this->createSimpleJob();
        $this->getQueue()->push($job);
        $this->getQueue()->run(false);

        $this->assertEquals(1, $this->getQueue()->getStatisticsProvider()->getDoneCount());
    }

    protected function tearDown(): void
    {
        $this->getQueue()->messageHandler = null;
        $this->getQueue()->resolveConnection()->createCommand()
            ->delete($this->getQueue()->tableName)
            ->execute();

        parent::tearDown();
    }
}
