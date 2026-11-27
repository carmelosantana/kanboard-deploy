<?php

namespace Kanboard\Plugin\Deploy\Backend\Http;

interface Transport
{
    public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed;

    public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed;
}
