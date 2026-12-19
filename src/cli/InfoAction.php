<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\cli;

use yii\base\NotSupportedException;
use yii\helpers\Console;
use yii\queue\interfaces\DelayedCountInterface;
use yii\queue\interfaces\DoneCountInterface;
use yii\queue\interfaces\ReservedCountInterface;
use yii\queue\interfaces\StatisticsProviderInterface;
use yii\queue\interfaces\WaitingCountInterface;

/**
 * Info about queue status.
 *
 * @author Kalmer Kaurson <kalmerkaurson@gmail.com>
 */
class InfoAction extends Action
{
    /**
     * @var Queue
     */
    public Queue $queue;

    /**
     * Info about queue status.
     */
    public function run(): void
    {
        if (!($this->queue instanceof StatisticsProviderInterface)) {
            throw new NotSupportedException('Queue does not support ' . StatisticsProviderInterface::class);
        }

        $controller = $this->getConsoleController();
        $controller->stdout('Jobs' . PHP_EOL, Console::FG_GREEN);
        $statisticsProvider = $this->queue->getStatisticsProvider();

        if ($statisticsProvider instanceof WaitingCountInterface) {
            $controller->stdout('- waiting: ', Console::FG_YELLOW);
            $controller->stdout($statisticsProvider->getWaitingCount() . PHP_EOL);
        }

        if ($statisticsProvider instanceof DelayedCountInterface) {
            $controller->stdout('- delayed: ', Console::FG_YELLOW);
            $controller->stdout($statisticsProvider->getDelayedCount() . PHP_EOL);
        }

        if ($statisticsProvider instanceof ReservedCountInterface) {
            $controller->stdout('- reserved: ', Console::FG_YELLOW);
            $controller->stdout($statisticsProvider->getReservedCount() . PHP_EOL);
        }

        if ($statisticsProvider instanceof DoneCountInterface) {
            $controller->stdout('- done: ', Console::FG_YELLOW);
            $controller->stdout($statisticsProvider->getDoneCount() . PHP_EOL);
        }
    }
}
