<?php

namespace Kanboard\Plugin\Deploy\Model;

use Closure;
use Pimple\Container;
use SensitiveParameterValue;

/**
 * Reads a Dokploy key before a transaction opens and hands it out inside. Vault opens a transaction of its own for every
 * read, and no database nests them, so a read inside a target's lock always fails.
 */
final class HeldKeys
{
    /** @var array<string, SensitiveParameterValue|KeyUnavailable> */
    private array $held = [];

    public function __construct(private readonly Container $container)
    {
    }

    /** Runs the operation with the key at hand. A failed read surfaces where the operation asks for the key. */
    public function hold(#[\SensitiveParameter] string $ref, string $jobRef, Closure $operation): mixed
    {
        try {
            $this->held[$ref] = new SensitiveParameterValue($this->container['deployKeySource']->key($ref, $jobRef));
        } catch (KeyUnavailable $e) {
            $this->held[$ref] = $e;
        }
        try {
            return $operation();
        } finally {
            unset($this->held[$ref]);
        }
    }

    public function key(#[\SensitiveParameter] string $ref, string $jobRef): string
    {
        $held = $this->held[$ref] ?? null;
        if ($held instanceof KeyUnavailable) {
            throw $held;
        }

        return $held === null ? $this->container['deployKeySource']->key($ref, $jobRef) : $held->getValue();
    }
}
