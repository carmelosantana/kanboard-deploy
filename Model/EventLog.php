<?php

namespace Kanboard\Plugin\Deploy\Model;

use PDOException;
use Pimple\Container;
use RuntimeException;

final class EventLog
{
    private const TABLE = 'deploy_events';

    public function __construct(private readonly Container $container)
    {
    }

    public function append(int $requestId, ?int $actorId, string $event, array $data = []): void
    {
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        $pdo = $this->container['db']->getConnection();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO '.self::TABLE.' (request_id, at, actor_id, event, data) VALUES (?, ?, ?, ?, ?)',
            );
            $statement->execute([$requestId, ($this->container['deployClock'])(), $actorId, $event, $payload]);
        } catch (PDOException) {
            throw new RuntimeException('event_write_failed');
        }
    }

    public function forRequest(int $requestId): array
    {
        return $this->container['db']->table(self::TABLE)->eq('request_id', $requestId)->asc('id')->findAll();
    }
}
