<?php

namespace Kanboard\Plugin\Deploy\Model;

use RuntimeException;

final class KeyUnavailable extends RuntimeException
{
    public function __construct(private readonly string $reason)
    {
        parent::__construct('Deploy key unavailable');
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
