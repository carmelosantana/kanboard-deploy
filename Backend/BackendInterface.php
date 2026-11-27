<?php

namespace Kanboard\Plugin\Deploy\Backend;

/**
 * An adapter bound to one deployment connection.
 *
 * P1 adds cancel(), env() and setEnv().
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

    public function run(string $id): ?Run;

    public function log(string $runId, int $tail = 100): string;
}
