<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Kanboard\Plugin\Deploy\Plugin;
use ReflectionObject;
use function Kanboard\Plugin\Deploy\Schema\version_1;
use function Kanboard\Plugin\Deploy\Schema\version_2;
use function Kanboard\Plugin\Deploy\Schema\version_3;

trait DeployHarness
{
    private int $project;
    private int $otherProject;
    /** @var array<string, int> */
    private array $users = [];

    private function setUpDeploy(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $container = $this->container;
        version_1($container['db']->getConnection());
        version_2($container['db']->getConnection());
        version_3($container['db']->getConnection());

        $container['deployClock'] = $container->protect(static fn (): int => 1764000000);
        $container['deployKeySource'] = new class ($container['db']->getConnection()) {
            public function __construct(private readonly \PDO $pdo)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                // Vault opens a transaction of its own for every read, and no database nests them.
                if ($this->pdo->inTransaction()) {
                    throw new KeyUnavailable('vault_error');
                }

                return 'test-key-0123456789abcdef';
            }
        };
        $this->project = (int) $container['projectModel']->create(['name' => 'Web']);
        $this->otherProject = (int) $container['projectModel']->create(['name' => 'Other']);
        foreach ([
            'viewer' => Role::PROJECT_VIEWER,
            'member' => Role::PROJECT_MEMBER,
            'manager' => Role::PROJECT_MANAGER,
        ] as $name => $role) {
            $this->users[$name] = (int) $container['userModel']->create(['username' => $name]);
            $container['projectUserRoleModel']->addUser($this->project, $this->users[$name], $role);
        }
        $this->users['outsider'] = (int) $container['userModel']->create(['username' => 'outsider']);
        $container['projectUserRoleModel']->addUser($this->otherProject, $this->users['outsider'], Role::PROJECT_MANAGER);
        $this->users['admin'] = (int) $container['userModel']->getByUsername('admin')['id'];
        $this->users['bot'] = (int) $container['userModel']->create([
            'username' => 'bot',
            'role' => Role::APP_ADMIN,
        ]);
        $container['deployAgentCheck'] = new class ($this->users['bot']) {
            public function __construct(private readonly int $botId)
            {
            }

            public function isAgent(int $userId): bool
            {
                return $userId === $this->botId;
            }
        };
        (new Plugin($container))->initialize();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Release references to PDO before the next test recreates the database.
        foreach ((new ReflectionObject($this))->getProperties() as $property) {
            if (! $property->isStatic() && ! str_starts_with($property->getDeclaringClass()->getName(), 'PHPUnit\\')) {
                unset($this->{$property->getName()});
            }
        }
        gc_collect_cycles();
    }
}
