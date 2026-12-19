<?php

declare(strict_types=1);

namespace Solo\HttpClient\Internal;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Retry-After accepts delay-seconds or any HTTP-date (RFC 9110, sections 5.6.7 and 10.2.3).
 *
 * @internal
 */
final class RetryAfter
{
    /** A missing or invalid value leaves the backoff policy in control. */
    public static function milliseconds(string $value, int $now): ?int
    {
        $value = trim($value);
        if ($value === '' || str_contains($value, "\0")) {
            return null;
        }
        if (preg_match('/^\d+$/D', $value) === 1) {
            return (int) min(PHP_INT_MAX, (int) $value * 1000);
        }

        $utc = new DateTimeZone('UTC');
        if (preg_match('/^[a-zA-Z]+, (\d{2}-[a-zA-Z]{3}-)(\d{2})( \d{2}:\d{2}:\d{2} GMT)$/D', $value, $parts)) {
            // RFC 850 uses a rolling century ending 50 years from now, unlike PHP's fixed two-digit pivot.
            $limit = (new DateTimeImmutable('@' . $now))->modify('+50 years');
            $year = (int) $limit->format('Y');
            $year -= ($year - (int) $parts[2]) % 100;
            $date = DateTimeImmutable::createFromFormat('d-M-Y H:i:s \G\M\T', $parts[1] . $year . $parts[3], $utc);
            if ($date !== false && $date > $limit) {
                $date = $date->modify('-100 years');
            }
            $format = 'l, d-M-y H:i:s \G\M\T';
        } else {
            $format = match (strlen($value)) {
                29 => 'D, d M Y H:i:s \G\M\T',
                24 => $value[8] === ' ' ? 'D M  j H:i:s Y' : 'D M d H:i:s Y',
                default => null,
            };
            if ($format === null) {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat($format, $value, $utc);
        }

        // PHP silently normalizes impossible dates and mismatched weekdays.
        if ($date === false || $date->format($format) !== $value) {
            return null;
        }

        return (int) min(PHP_INT_MAX, max(0, $date->getTimestamp() - $now) * 1000);
    }
}
