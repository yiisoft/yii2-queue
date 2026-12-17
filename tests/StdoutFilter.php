<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests;

final class StdoutFilter extends \php_user_filter
{
    public const string NAME = 'tests.stdout';

    #[\Override]
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $offset = strlen($this->params->output);
        while ($bucket = stream_bucket_make_writeable($in)) {
            $this->params->output .= $bucket->data;
        }
        $consumed = strlen($this->params->output) - $offset;

        return PSFS_PASS_ON;
    }
}
