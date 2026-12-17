<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use Solo\HttpClient\File;

/**
 * Flattens multipart data and prepares validated parts for Guzzle.
 *
 * @phpstan-type Part array{name: string, contents: mixed, filename?: string, headers?: array<string, string>}
 * @internal
 */
final class Multipart
{
    /**
     * Flattens a field map ("tags" => ["a"] becomes "tags[0]") into multipart parts. No I/O happens here.
     *
     * @param array<array-key, mixed> $data
     * @return list<array{name: string, contents: mixed}>
     */
    public static function fields(#[\SensitiveParameter] array $data, string $prefix = ''): array
    {
        $fields = [];

        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : "{$prefix}[{$key}]";

            if (is_array($value)) {
                array_push($fields, ...self::fields($value, $name));
            } else {
                $fields[] = ['name' => $name, 'contents' => self::contents($name, $value)];
            }
        }

        return $fields;
    }

    private static function contents(string $name, #[\SensitiveParameter] mixed $value, bool $raw = false): mixed
    {
        return match (true) {
            $value instanceof File, $value instanceof StreamInterface, $value === null,
            is_string($value), is_bool($value), is_int($value), is_float($value) && is_finite($value),
            is_resource($value) && get_resource_type($value) === 'stream' => $value,
            // Guzzle also accepts streamed producers in a raw part.
            $raw && ($value instanceof \Iterator || is_callable($value)) => $value,
            $value instanceof \Stringable => (string) $value,
            default => throw new \InvalidArgumentException(
                'Unsupported value for multipart field "' . self::encodeParam($name) . '": ' . get_debug_type($value)
            ),
        };
    }

    /**
     * Applied to the "multipart" option of every request. Validates all parts before any File stream
     * is opened, expands nested arrays, percent-encodes names and file names, and validates part headers.
     *
     * @param array<array-key, mixed> $parts
     * @return list<array<string, mixed>>
     */
    public static function prepare(#[\SensitiveParameter] array $parts): array
    {
        /** @var list<Part> */
        $fields = [];

        foreach ($parts as $part) {
            $name = is_array($part) ? ($part['name'] ?? null) : null;
            if (!is_array($part) || !(is_string($name) || is_int($name)) || !array_key_exists('contents', $part)) {
                throw new \InvalidArgumentException('Each multipart part needs a "name" and "contents"');
            }

            if (is_array($part['contents'])) {
                if (isset($part['filename']) || isset($part['headers'])) {
                    throw new \InvalidArgumentException('"filename" and "headers" cannot be used with array contents');
                }
                array_push($fields, ...self::fields($part['contents'], (string) $name));
                continue;
            }

            $name = (string) $name;
            $field = ['name' => $name, 'contents' => self::contents($name, $part['contents'], raw: true)];
            if (isset($part['filename'])) {
                if (!is_string($part['filename'])) {
                    throw new \InvalidArgumentException('Multipart "filename" must be a string');
                }
                $field['filename'] = $part['filename'];
            }
            if (isset($part['headers'])) {
                if (!is_array($part['headers'])) {
                    throw new \InvalidArgumentException('Multipart "headers" must be an array');
                }
                $field['headers'] = [];
                foreach ($part['headers'] as $headerName => $value) {
                    $headerName = (string) $headerName;
                    $field['headers'][$headerName] = implode(', ', Headers::values($headerName, $value));
                }
            }
            $fields[] = $field;
        }

        return array_map(self::openPart(...), $fields);
    }

    /**
     * @param Part $part
     * @return array<string, mixed>
     */
    private static function openPart(#[\SensitiveParameter] array $part): array
    {
        $file = $part['contents'];
        if ($file instanceof File) {
            $part['contents'] = $file->openStream();
            $part['filename'] ??= $file->filename();
            if ($file->mimeType() !== null) {
                $headers = Utils::caselessRemove(['Content-Type'], $part['headers'] ?? []);
                $part['headers'] = ['Content-Type' => $file->mimeType()] + $headers;
            }
        } elseif (is_resource($file)) {
            $part['contents'] = BorrowedStream::wrap($file);
        }

        $part['name'] = self::encodeParam($part['name']);
        if (isset($part['filename'])) {
            $part['filename'] = self::encodeParam($part['filename']);
        }

        return $part;
    }

    /** Quoted multipart parameters must not allow quotes, escapes or new header lines. */
    private static function encodeParam(string $value): string
    {
        return (string) preg_replace_callback(
            '/["\\\\\x00-\x1F\x7F]/',
            static fn(array $match): string => rawurlencode($match[0]),
            $value
        );
    }
}
