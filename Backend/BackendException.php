<?php

namespace Kanboard\Plugin\Deploy\Backend;

use RuntimeException;

final class BackendException extends RuntimeException
{
    public function __construct(
        private readonly string $reason,
        private readonly ?int $status = null,
        #[\SensitiveParameter] private readonly string $detail = '',
    ) {
        parent::__construct('Dokploy '.$reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function detail(): string
    {
        return $this->detail;
    }
}
