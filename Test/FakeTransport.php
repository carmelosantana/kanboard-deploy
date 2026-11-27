<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use LogicException;

final class FakeTransport implements Transport
{
    public array $requests = [];
    public array $replies = [];

    public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed
    {
        $path = $this->record('GET', $url, $query);
        if (array_key_exists($path, $this->replies)) {
            return $this->replies[$path];
        }

        $fixture = __DIR__.'/fixtures/dokploy/'.basename($path).'.json';
        if (!is_file($fixture)) {
            throw new LogicException('Unexpected Dokploy GET');
        }

        return json_decode(file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
    }

    public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed
    {
        $path = $this->record('POST', $url, $body);

        return $this->replies[$path] ?? null;
    }

    private function record(string $method, string $url, array $data): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $this->requests[] = [$method, $path, $data];

        return $path;
    }
}
