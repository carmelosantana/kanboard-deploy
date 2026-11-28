<?php

namespace Kanboard\Plugin\Deploy\Backend;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\Dokploy\DokployBackend;
use Kanboard\Plugin\Deploy\Backend\Dokploy\DokployClient;
use Kanboard\Plugin\Deploy\Backend\Http\StreamTransport;
use Kanboard\Plugin\Deploy\Backend\Http\Transport;

final class BackendRegistry
{
    public function __construct(private readonly ?Transport $transport = null)
    {
    }

    public function get(string $name, array $connection = [], #[\SensitiveParameter] string $key = ''): BackendInterface
    {
        if ($name !== 'dokploy') {
            throw new InvalidArgumentException('Unknown deploy backend');
        }
        if (!is_string($connection['base_url'] ?? null) || $connection['base_url'] === '') {
            throw new InvalidArgumentException('Missing deploy backend URL');
        }

        $allowPrivate = in_array($connection['allow_private'] ?? false, [true, 1, '1'], true);
        $transport = $this->transport ?? new StreamTransport($allowPrivate);

        return new DokployBackend(new DokployClient($connection['base_url'], $key, $transport));
    }
}
