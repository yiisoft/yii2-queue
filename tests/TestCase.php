<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace tests;

use Yii;

/**
 * Base Test Case.
 *
 * @author Roman Zhuravlev <zhuravljov@gmail.com>
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected function removeRuntimeFiles(string $pattern): void
    {
        $files = glob(Yii::getAlias('@runtime/' . $pattern));
        if ($files === false) {
            $this->fail("Cannot list runtime files matching $pattern.");
        }
        foreach ($files as $fileName) {
            if (is_file($fileName)) {
                unlink($fileName);
            }
        }
    }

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
