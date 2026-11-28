<?php

namespace Kanboard\Plugin\Deploy\Backend;

/**
 * An adapter bound to one deployment connection.
 */
interface BackendInterface
{
    public function check(): CheckResult;

    public function tree(): Tree;

    /** @param array{service_kind: string, service_id: string} $target */
    public function deploy(array $target, string $token): void;

    /** @param array{service_kind: string, service_id: string} $target */
    public function redeploy(array $target, string $token): void;

    /** @param array{service_kind: string, service_id: string} $target */
    public function findRun(array $target, string $token): ?Run;

    /** @param array{service_kind: string, service_id: string} $target */
    public function runById(array $target, string $id): ?Run;

    /** @param array{service_kind: string, service_id: string} $target */
    public function cancel(array $target, ?string $runId): void;

    /** @param array{service_kind: string, service_id: string} $target */
    public function env(array $target): string;

    /** @param array{service_kind: string, service_id: string} $target */
    public function setEnv(array $target, #[\SensitiveParameter] string $env): void;

    public function log(string $runId, int $tail = 100): string;
}
