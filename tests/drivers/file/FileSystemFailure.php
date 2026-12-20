<?php

/**
 * @link https://www.yiiframework.com/
 * @copyright Copyright (c) 2008 Yii Software LLC
 * @license https://www.yiiframework.com/license/
 */

declare(strict_types=1);

namespace yii\queue\file;

// Only the file driver resolves these functions. Delegate normally outside failure tests.
final class FileSystemFailure
{
    public static ?string $operation = null;
    public static ?\Closure $afterRead = null;
}

/** @return list<string>|false */
function glob(string $pattern): array|false
{
    return FileSystemFailure::$operation === 'glob' ? false : \glob($pattern);
}

/**
 * @param resource $stream
 * @param int<0, 7> $operation
 */
function flock($stream, int $operation): bool
{
    return FileSystemFailure::$operation !== 'flock' && \flock($stream, $operation);
}

/** @param resource $stream */
function stream_get_contents($stream): string|false
{
    return FileSystemFailure::$operation === 'stream_get_contents' ? false : \stream_get_contents($stream);
}

function file_get_contents(string $path): string|false
{
    $message = \file_get_contents($path);
    if (FileSystemFailure::$afterRead !== null) {
        (FileSystemFailure::$afterRead)();
    }
    return $message;
}
