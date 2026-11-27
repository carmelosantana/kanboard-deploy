<?php

namespace Kanboard\Plugin\Deploy\Backend;

final readonly class CheckResult
{
    public function __construct(
        public ?string $version,
        public string $role,
        public int $projects,
    ) {
    }

    /** @return array{version: ?string, role: string, projects: int} */
    public function toArray(): array
    {
        return ['version' => $this->version, 'role' => $this->role, 'projects' => $this->projects];
    }
}
