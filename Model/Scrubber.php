<?php

namespace Kanboard\Plugin\Deploy\Model;

final class Scrubber
{
    public static function scrub(
        #[\SensitiveParameter] string $log,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $knownValues,
    ): string {
        $replacements = [];
        if ($key !== '') {
            self::addVariants($replacements, $key);
        }
        foreach ($knownValues as $value) {
            if (is_string($value) && mb_strlen($value, 'UTF-8') > 5) {
                self::addVariants($replacements, $value);
            }
        }

        // strtr prefers longer matches and does not scan the replacement text.
        $log = strtr(self::stripAnsi($log), $replacements);
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $log, -1, PREG_SPLIT_NO_EMPTY);

        return implode('', array_slice($lines, -200));
    }

    private static function addVariants(
        #[\SensitiveParameter] array &$replacements,
        #[\SensitiveParameter] string $secret,
    ): void {
        $variants = [$secret, rawurlencode($secret), urlencode($secret)];
        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $json = json_encode($secret, $flags);
            if ($json !== false) {
                $variants[] = substr($json, 1, -1);
            }
        }
        foreach ($variants as $variant) {
            $variant = self::stripAnsi($variant);
            if ($variant !== '') {
                $replacements[$variant] = '[redacted]';
            }
        }
    }

    private static function stripAnsi(#[\SensitiveParameter] string $text): string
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
