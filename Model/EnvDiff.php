<?php

namespace Kanboard\Plugin\Deploy\Model;

use InvalidArgumentException;

final class EnvDiff
{
    private const KEY = '[A-Za-z_][A-Za-z0-9_]{0,127}';

    /** @return array{lines: list<string>, values: array<string, string>} */
    public static function parse(#[\SensitiveParameter] string $current): array
    {
        [$lines, $values] = self::scan($current);

        return ['lines' => $lines, 'values' => $values];
    }

    public static function apply(
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] array $set,
        array $unset,
    ): string {
        self::validate($set, $unset);
        [$lines, , $positions] = self::scan($current);
        foreach ($unset as $key) {
            foreach ($positions[$key] ?? [] as $position) {
                unset($lines[$position]);
            }
        }

        $append = [];
        foreach ($set as $key => $value) {
            $assignment = $key.'='.$value;
            if (isset($positions[$key])) {
                $position = $positions[$key][array_key_last($positions[$key])];
                $line = $lines[$position];
                $ending = substr($line, strlen(rtrim($line, "\r\n")));
                $lines[$position] = $assignment.$ending;
            } else {
                $append[] = $assignment;
            }
        }

        $result = implode('', $lines);
        if ($append === []) {
            return $result;
        }

        preg_match('/(\r\n|\r|\n)[^\r\n]*\z/', $current, $match);
        $ending = $match[1] ?? "\n";
        if ($result !== '' && ! preg_match('/[\r\n]\z/', $result)) {
            $result .= $ending;
        }

        return $result.implode($ending, $append).(preg_match('/[\r\n]\z/', $current) ? $ending : '');
    }

    public static function keys(#[\SensitiveParameter] array $set, array $unset): array
    {
        self::validate($set, $unset);
        $keys = [];
        foreach ($set as $key => $value) {
            $keys[$key] = ['op' => 'set', 'sha256' => self::hash($value)];
        }
        foreach ($unset as $key) {
            $keys[$key] = ['op' => 'unset', 'sha256' => null];
        }

        return $keys;
    }

    /** @return list<string> */
    public static function masked(
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] array $set,
        array $unset,
    ): array {
        self::validate($set, $unset);
        [, $values] = self::scan($current);
        $diff = [];
        foreach (array_keys($set) as $key) {
            $diff[] = (isset($values[$key]) ? '~ ' : '+ ').$key.'=••••';
        }
        foreach (array_unique($unset) as $key) {
            $diff[] = '- '.$key;
        }

        return $diff;
    }

    public static function hash(#[\SensitiveParameter] string $current): string
    {
        return hash('sha256', $current);
    }

    private static function scan(#[\SensitiveParameter] string $current): array
    {
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $current, -1, PREG_SPLIT_NO_EMPTY);
        $values = [];
        $positions = [];
        foreach ($lines as $position => $line) {
            if (preg_match('/\A('.self::KEY.')=([^\r\n]*)/', $line, $match)) {
                $values[$match[1]] = $match[2];
                $positions[$match[1]][] = $position;
            }
        }

        return [$lines, $values, $positions];
    }

    private static function validate(#[\SensitiveParameter] array $set, array $unset): void
    {
        $count = count($set) + count($unset);
        if ($count < 1 || $count > 100) {
            throw new InvalidArgumentException('bad_env');
        }

        $keyPattern = '/\A'.self::KEY.'\z/';
        foreach ($set as $key => $value) {
            // A line break could introduce an assignment outside the reviewed selector.
            if (! is_string($key) || ! preg_match($keyPattern, $key)
                || ! is_string($value) || strlen($value) > 32768 || strpbrk($value, "\r\n") !== false
            ) {
                throw new InvalidArgumentException('bad_env');
            }
        }
        foreach ($unset as $key) {
            if (! is_string($key) || ! preg_match($keyPattern, $key) || array_key_exists($key, $set)) {
                throw new InvalidArgumentException('bad_env');
            }
        }
    }
}
