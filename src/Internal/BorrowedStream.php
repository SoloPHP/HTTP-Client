<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Closing or discarding a PSR-7 wrapper must leave the caller's PHP stream open.
 *
 * @internal
 */
final class BorrowedStream
{
    /**
     * @param resource $resource
     */
    public static function wrap($resource): StreamInterface
    {
        $stream = Utils::streamFor($resource);

        return FnStream::decorate($stream, ['close' => static function () use ($stream): void {
            $stream->detach();
        }]);
    }
}
