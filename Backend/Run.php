<?php

namespace Kanboard\Plugin\Deploy\Backend;

final readonly class Run
{
    public function __construct(
        public string $id,
        public ?string $title,
        public string $status,
        public string $createdAt,
        public ?string $startedAt,
        public ?string $finishedAt,
    ) {
    }
}
