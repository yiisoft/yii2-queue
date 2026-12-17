<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests;

/**
 * Base Test Case.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected function captureStdout(callable $callback): string
    {
        // Yii writes directly to STDOUT, bypassing PHP output buffering.
        $capture = new \stdClass();
        $capture->output = '';
        if (!in_array(StdoutFilter::NAME, stream_get_filters(), true)) {
            stream_filter_register(StdoutFilter::NAME, StdoutFilter::class);
        }
        $filter = stream_filter_append(STDOUT, StdoutFilter::NAME, STREAM_FILTER_WRITE, $capture);
        $this->assertIsResource($filter);
        try {
            $callback();
        } finally {
            stream_filter_remove($filter);
        }

        return $capture->output;
    }
}
