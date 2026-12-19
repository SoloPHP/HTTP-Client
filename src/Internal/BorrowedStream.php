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
     * @param StreamInterface|resource $resource A PSR-7 stream is returned as is.
     */
    public static function wrap($resource): StreamInterface
    {
        if ($resource instanceof StreamInterface) {
            return $resource;
        }
        $stream = Utils::streamFor($resource);

        return FnStream::decorate($stream, ['close' => static function () use ($stream): void {
            $stream->detach();
        }]);
    }
}
