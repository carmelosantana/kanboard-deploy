<?php

namespace Kanboard\Plugin\Deploy\Model;

final class Scrubber
{
    public const STORED_LINES = 200;
    private const STORED_BYTES = 65536;

    public static function scrub(
        #[\SensitiveParameter] string $log,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $knownValues,
        int $tail = self::STORED_LINES,
    ): string {
        $secrets = [];
        if ($key !== '') {
            $secrets[] = $key;
        }
        foreach ($knownValues as $value) {
            if (self::isEnvSecret($value)) {
                $secrets[] = $value;
            }
        }

        return self::tail(self::redact(self::stripAnsi($log), $secrets), $tail);
    }

    public static function storedTail(#[\SensitiveParameter] string $log): string
    {
        return self::tail($log, self::STORED_LINES, self::STORED_BYTES);
    }

    public static function tail(#[\SensitiveParameter] string $log, int $tail, int $maxBytes = PHP_INT_MAX): string
    {
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $log, -1, PREG_SPLIT_NO_EMPTY);
        $end = count($lines);
        $start = $end;
        $first = max(0, $start - $tail);
        while ($start > $first) {
            $line = $lines[$start - 1];
            $length = strlen($line);
            if ($length > $maxBytes) {
                if ($start === $end) {
                    // Skip any UTF-8 continuation bytes at the start of the suffix.
                    return preg_replace('/\A[\x80-\xBF]+/', '', substr($line, $length - $maxBytes));
                }
                break;
            }
            $maxBytes -= $length;
            --$start;
        }

        return implode('', array_slice($lines, $start));
    }

    public static function isEnvSecret(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && mb_strlen($value, 'UTF-8') > 5;
    }

    private static function redact(
        #[\SensitiveParameter] string $log,
        #[\SensitiveParameter] array $secrets,
    ): string {
        $matches = [];
        foreach (array_unique($secrets) as $secret) {
            foreach (self::literalVariants($secret) as $variant) {
                self::findMatches($matches, $log, self::stripAnsi($variant));
            }
            foreach (array_unique([rawurlencode($secret), urlencode($secret)]) as $variant) {
                if ($variant !== $secret) {
                    self::findMatches($matches, $log, $variant, true);
                }
            }
        }

        // Merge overlapping matches so no portion of either secret survives.
        ksort($matches);
        $result = '';
        $cursor = 0;
        foreach ($matches as $start => $end) {
            if ($start >= $cursor) {
                $result .= substr($log, $cursor, $start - $cursor).'[redacted]';
            }
            $cursor = max($cursor, $end);
        }

        return $result.substr($log, $cursor);
    }

    private static function literalVariants(
        #[\SensitiveParameter] string $secret,
    ): array {
        $variants = [$secret];
        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $json = json_encode($secret, $flags);
            if ($json !== false) {
                $variants[] = substr($json, 1, -1);
            }
        }
        return array_unique($variants);
    }

    private static function findMatches(
        array &$matches,
        #[\SensitiveParameter] string $log,
        #[\SensitiveParameter] string $variant,
        bool $urlEncoded = false,
    ): void {
        if ($variant === '') {
            return;
        }

        $length = strlen($variant);
        $firstEscape = $urlEncoded ? strpos($variant, '%') : false;
        $prefix = $firstEscape === false ? $variant : substr($variant, 0, $firstEscape + 1);
        $offset = 0;
        while (($start = strpos($log, $prefix, $offset)) !== false) {
            $offset = $start + 1;
            if ($firstEscape !== false) {
                $candidate = preg_replace_callback(
                    '/%[0-9a-fA-F]{2}/',
                    static fn (array $match): string => strtoupper($match[0]),
                    substr($log, $start, $length),
                );
                if ($candidate !== $variant) {
                    continue;
                }
            }
            $matches[$start] = max($matches[$start] ?? 0, $start + $length);
        }
    }

    public static function stripAnsi(#[\SensitiveParameter] string $text): string
    {
        // Strip control strings, CSI sequences and single escape sequences.
        $text = preg_replace(
            '#\x1b(?:[\]PX^_].*?(?:\x07|\x1b\x5c|\z)|\[[0-?]*[ -/]*[@-~]|[ -/]*[0-~])#s',
            '',
            $text,
        ) ?? '';

        return str_replace("\x1b", '', $text);
    }
}
