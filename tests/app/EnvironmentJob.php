<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests\app;

use yii\queue\Queue;

final class EnvironmentJob extends SimpleJob
{
    public function execute(Queue $queue): void
    {
        file_put_contents($this->getFileName(), (string) getenv($this->uid));
    }
}
