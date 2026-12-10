<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\cli;

use tests\cli\providers\DelayedCountProvider;
use tests\cli\providers\DoneCountProvider;
use tests\cli\providers\ReservedCountProvider;
use tests\cli\providers\WaitingCountProvider;
use tests\TestCase;
use yii\base\InvalidConfigException;
use yii\base\Module;
use yii\console\Controller;
use yii\helpers\Console;
use yii\queue\cli\InfoAction;

/**
 * Info Action Test.
 *
 * @author Kalmer Kaurson <kalmerkaurson@gmail.com>
 */
final class InfoActionTest extends TestCase
{
    public function testRejectsNonConsoleController(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('The controller must be console controller.');

        new InfoAction('info', new \yii\web\Controller('test', new Module('testModule')));
    }

    public function testRequiresConfiguredQueue(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('A CLI queue must be configured for this action.');

        new InfoAction('info', new Controller('test', new Module('testModule')));
    }

    public function testWaitingCount(): void
    {
        $controller = $this->getMockBuilder(Controller::class)
            ->setConstructorArgs(['testController', new Module('testModule')])
            ->getMock();

        $controller
            ->expects($this->exactly(3))
            ->method('stdout')
            ->willReturnOnConsecutiveCalls(
                [
                    'Jobs' . PHP_EOL,
                    Console::FG_GREEN,
                ],
                [
                    '- waiting: ',
                    Console::FG_YELLOW,
                ],
                [
                    10 . PHP_EOL
                ]
            );

        $queue = $this->getMockBuilder(Queue::class)->getMock();

        $provider = $this->getMockBuilder(WaitingCountProvider::class)
            ->setConstructorArgs([$queue])
            ->getMock();
        $provider
            ->expects($this->once())
            ->method('getWaitingCount')
            ->willReturn(10);

        $queue
            ->expects($this->once())
            ->method('getStatisticsProvider')
            ->willReturn($provider);

        $action = (new InfoAction('infoAction', $controller, [
            'queue' => $queue,
        ]));
        $action->run();
    }

    public function testDelayedCount(): void
    {
        $controller = $this->getMockBuilder(Controller::class)
            ->setConstructorArgs(['testController', new Module('testModule')])
            ->getMock();

        $controller
            ->expects($this->exactly(3))
            ->method('stdout')
            ->willReturnOnConsecutiveCalls(
                [
                    'Jobs' . PHP_EOL,
                    Console::FG_GREEN,
                ],
                [
                    '- delayed: ',
                    Console::FG_YELLOW,
                ],
                [
                    10 . PHP_EOL
                ]
            );

        $queue = $this->getMockBuilder(Queue::class)->getMock();

        $provider = $this->getMockBuilder(DelayedCountProvider::class)
            ->setConstructorArgs([$queue])
            ->getMock();
        $provider
            ->expects($this->once())
            ->method('getDelayedCount')
            ->willReturn(10);

        $queue
            ->expects($this->once())
            ->method('getStatisticsProvider')
            ->willReturn($provider);

        $action = (new InfoAction('infoAction', $controller, [
            'queue' => $queue,
        ]));
        $action->run();
    }

    public function testReservedCount(): void
    {
        $controller = $this->getMockBuilder(Controller::class)
            ->setConstructorArgs(['testController', new Module('testModule')])
            ->getMock();

        $controller
            ->expects($this->exactly(3))
            ->method('stdout')
            ->willReturnOnConsecutiveCalls(
                [
                    'Jobs' . PHP_EOL,
                    Console::FG_GREEN,
                ],
                [
                    '- reserved: ',
                    Console::FG_YELLOW,
                ],
                [
                    10 . PHP_EOL
                ]
            );

        $queue = $this->getMockBuilder(Queue::class)->getMock();

        $provider = $this->getMockBuilder(ReservedCountProvider::class)
            ->setConstructorArgs([$queue])
            ->getMock()
        ;
        $provider
            ->expects($this->once())
            ->method('getReservedCount')
            ->willReturn(10);

        $queue
            ->expects($this->once())
            ->method('getStatisticsProvider')
            ->willReturn($provider);

        $action = (new InfoAction('infoAction', $controller, [
            'queue' => $queue,
        ]));
        $action->run();
    }

    public function testDoneCount(): void
    {
        $controller = $this->getMockBuilder(Controller::class)
            ->setConstructorArgs(['testController', new Module('testModule')])
            ->getMock();

        $controller
            ->expects($this->exactly(3))
            ->method('stdout')
            ->willReturnOnConsecutiveCalls(
                [
                    'Jobs' . PHP_EOL,
                    Console::FG_GREEN,
                ],
                [
                    '- done: ',
                    Console::FG_YELLOW,
                ],
                [
                    10 . PHP_EOL
                ]
            );

        $queue = $this->getMockBuilder(Queue::class)->getMock();

        $provider = $this->getMockBuilder(DoneCountProvider::class)
            ->setConstructorArgs([$queue])
            ->getMock();
        $provider
            ->expects($this->once())
            ->method('getDoneCount')
            ->willReturn(10);

        $queue
            ->expects($this->once())
            ->method('getStatisticsProvider')
            ->willReturn($provider);

        $action = (new InfoAction('infoAction', $controller, [
            'queue' => $queue,
        ]));
        $action->run();
    }
}
