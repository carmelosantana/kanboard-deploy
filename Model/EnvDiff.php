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
            if (isset($positions[$key])) {
                $position = $positions[$key][array_key_last($positions[$key])];
                $line = $lines[$position];
                $prefix = substr($line, 0, strpos($line, '=') + 1);
                $ending = substr($line, strlen(rtrim($line, "\r\n")));
                $lines[$position] = $prefix.$value.$ending;
            } else {
                $append[] = $key.'='.$value;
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
        return self::maskedKeys($current, self::keys($set, $unset));
    }

    /** @return list<string> */
    public static function maskedKeys(
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] array $envKeys,
    ): array {
        [, $values] = self::scan($current);
        $diff = [];
        foreach ($envKeys as $key => $change) {
            $op = $change['op'] ?? null;
            if ($op === 'set') {
                $diff[] = (isset($values[$key]) ? '~ ' : '+ ').$key.'=••••';
            } elseif ($op === 'unset' && isset($values[$key])) {
                $diff[] = '- '.$key;
            }
        }

        return $diff;
    }

    public static function hash(#[\SensitiveParameter] string $current): string
    {
        return hash('sha256', $current);
    }

    /** @return list<string> */
    public static function values(#[\SensitiveParameter] string $current, ?array $keys = null): array
    {
        // Shadowed assignments can still occur in logs.
        [, , , $assignments] = self::scan($current);
        $values = [];
        $selected = $keys === null ? null : array_fill_keys($keys, true);
        foreach ($assignments as [$key, $value]) {
            if ($selected !== null && ! isset($selected[$key])) {
                continue;
            }
            $values[] = $value;
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[0] === $value[-1]) {
                $inner = substr($value, 1, -1);
                $values[] = $inner;
                if ($value[0] === '"') {
                    $unescaped = strtr($inner, ['\"' => '"', '\\\\' => '\\']);
                    if ($unescaped !== $inner) {
                        $values[] = $unescaped;
                    }
                }
            }
        }

        return $values;
    }

    private static function scan(#[\SensitiveParameter] string $current): array
    {
        $lines = preg_split('/(?<=\n)|(?<=\r)(?!\n)/', $current, -1, PREG_SPLIT_NO_EMPTY);
        $values = [];
        $positions = [];
        $assignments = [];
        foreach ($lines as $position => $line) {
            if (preg_match('/\A[ \t]*(?:export )?('.self::KEY.')=([^\r\n]*)/', $line, $match)) {
                $values[$match[1]] = $match[2];
                $positions[$match[1]][] = $position;
                $assignments[] = [$match[1], $match[2]];
            }
        }

        return [$lines, $values, $positions, $assignments];
    }

    private static function validate(#[\SensitiveParameter] array $set, array $unset): void
    {
        if ($set === [] && $unset === []) {
            throw new InvalidArgumentException('bad_env');
        }

        $keyPattern = '/\A'.self::KEY.'\z/';
        $bytes = 0;
        foreach ($set as $key => $value) {
            // A line break could introduce an assignment outside the reviewed selector.
            if (! is_string($key) || ! preg_match($keyPattern, $key)
                || ! is_string($value) || strlen($value) > 32768 || strpbrk($value, "\r\n") !== false
            ) {
                throw new InvalidArgumentException('bad_env');
            }
            $bytes += strlen($value);
        }
        if ($bytes > 262144) {
            throw new InvalidArgumentException('bad_env');
        }
        $distinctUnset = [];
        foreach ($unset as $key) {
            if (! is_string($key) || ! preg_match($keyPattern, $key) || array_key_exists($key, $set)) {
                throw new InvalidArgumentException('bad_env');
            }
            $distinctUnset[$key] = true;
        }
        if (count($set) + count($distinctUnset) > 100) {
            throw new InvalidArgumentException('bad_env');
        }
    }
}
