<?php

namespace Kanboard\Plugin\Deploy\Backend\Http;

/** @internal */
final readonly class Response
{
    public function __construct(
        public int $status,
        #[\SensitiveParameter] public string $body,
    ) {
    }

    public function isSuccessful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }
}
