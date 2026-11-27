<?php

namespace Kanboard\Plugin\Deploy\Backend\Dokploy;

use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;
use SensitiveParameterValue;

final class DokployClient
{
    private readonly string $apiUrl;
    private readonly SensitiveParameterValue $key;

    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter] string $key,
        private readonly Transport $transport,
    ) {
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new BackendException('insecure_url');
        }

        $this->apiUrl = rtrim($baseUrl, '/').'/api/';
        $this->key = new SensitiveParameterValue($key);
    }

    public function get(string $procedure, array $query = []): mixed
    {
        return $this->transport->get($this->apiUrl.$procedure, $query, $this->key->getValue());
    }

    public function post(string $procedure, array $body): void
    {
        $this->transport->post($this->apiUrl.$procedure, $body, $this->key->getValue());
    }
}
