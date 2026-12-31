<?php

declare(strict_types=1);

namespace Inventoros\Plugins\Shopify\Kit\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads a Retry-After header: delta seconds ("2", or "2.0" as Shopify sends
 * it) or an HTTP date. Unreadable or missing values fall back to $default.
 */
final class RetryAfter
{
    public static function seconds(?string $header, int $default = 2): int
    {
        $header = trim((string) $header);

        if ($header === '') {
            return $default;
        }

        if (preg_match('/^\d+(?:\.\d+)?$/D', $header) === 1) {
            $seconds = ceil((float) $header);

            return $seconds >= PHP_INT_MAX ? $default : max(1, (int) $seconds);
        }

        // HTTP accepts three date forms. A natural-language date parser
        // would also accept relative times such as "tomorrow".
        foreach (['D, d M Y H:i:s \G\M\T', DATE_RFC850, 'D M j H:i:s Y'] as $format) {
            $at = DateTimeImmutable::createFromFormat($format, $header, new DateTimeZone('UTC'));
            if ($at !== false && DateTimeImmutable::getLastErrors() === false) {
                return max(1, (int) ceil(now()->diffInSeconds($at, false)));
            }
        }

        return $default;
    }
}
