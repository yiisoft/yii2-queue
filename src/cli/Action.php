<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\cli;

use yii\base\Action as BaseAction;
use yii\base\InvalidConfigException;
use yii\console\Controller as ConsoleController;

/**
 * Base Command Action.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
abstract class Action extends BaseAction
{
    /**
     * @var Queue
     */
    public Queue $queue;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        parent::init();

        $controller = $this->getConsoleController();
        $queue = $controller instanceof Command ? ($controller->queue ?? null) : ($this->queue ?? null);
        if ($queue === null) {
            throw new InvalidConfigException('A CLI queue must be configured for this action.');
        }

        $this->queue = $queue;
    }

    protected function getConsoleController(): ConsoleController
    {
        if (!$this->controller instanceof ConsoleController) {
            throw new InvalidConfigException('The controller must be console controller.');
        }

        return $this->controller;
    }

    /**
     * @param string $string
     * @return string
     */
    protected function format(string $string): string
    {
        return call_user_func_array([$this->getConsoleController(), 'ansiFormat'], func_get_args());
    }
}
