<?php

namespace Kanboard\Plugin\Deploy\Model;

final class Ref
{
    public const PATTERN = '~^vault://[1-9][0-9]{0,9}/[A-Za-z0-9%._-]{1,128}$~D';

    public static function valid(#[\SensitiveParameter] mixed $ref): bool
    {
        return is_string($ref) && preg_match(self::PATTERN, $ref) === 1;
    }
}
