<?php

namespace Kanboard\Plugin\Deploy\Backend;

final readonly class Tree
{
    /**
     * @param list<array{
     *     remote_project_id: string, project_name: string, environment_id: string, environment_name: string,
     *     service_kind: string, service_id: string, service_name: string, status: ?string
     * }> $entries
     */
    public function __construct(public array $entries)
    {
    }
}
