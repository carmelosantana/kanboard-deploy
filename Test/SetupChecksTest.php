<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\SetupChecks;

final class SetupChecksTest extends DeployPageTestCase
{
    public function testChecksReportMissingDependenciesAndDefaultSealPath(): void
    {
        $this->bootPage();
        $prior = getenv('DEPLOY_SEAL_KEY_FILE');
        putenv('DEPLOY_SEAL_KEY_FILE');
        try {
            $checks = (new SetupChecks($this->container))->all();
            $this->assertEqualsCanonicalizing(['vault', 'foreman', 'seal_key', 'sodium', 'connections'], array_keys($checks));
            foreach ($checks as $status) {
                $this->assertContains($status, ['ok', 'warn', 'fail']);
            }
            $this->assertSame('fail', $checks['vault']);
            $this->assertSame('fail', $checks['foreman']);
            $this->assertSame('fail', $checks['seal_key']);
            $this->assertSame('warn', $checks['connections']);
        } finally {
            putenv($prior === false ? 'DEPLOY_SEAL_KEY_FILE' : 'DEPLOY_SEAL_KEY_FILE='.$prior);
        }
    }

    /** @dataProvider noticeUsers */
    public function testNoticeRendersOnlyForAdmins(string $user, bool $visible): void
    {
        $this->bootPage('/?controller=ConfigController&action=index');
        $this->signIn($user);
        $body = $this->container['helper']->hook->render('template:layout:top');
        $this->assertSame($visible, str_contains($body, 'deploy-setup-notice'));
    }

    public static function noticeUsers(): iterable
    {
        yield ['admin', true];
        yield ['manager', false];
    }

    /** @dataProvider noticePages */
    public function testNoticeRendersOnlyWhereAnAdminCanActOnIt(string $uri, bool $visible): void
    {
        // Mutation: render on every page (a red box above the dashboard and every board).
        $this->bootPage($uri);
        $this->signIn('admin');
        $body = $this->container['helper']->hook->render('template:layout:top');
        $this->assertSame($visible, str_contains($body, 'deploy-setup-notice'));
    }

    public static function noticePages(): iterable
    {
        yield 'settings area' => ['/?controller=ConfigController&action=index', true];
        yield 'settings area, another page' => ['/?controller=ConfigController&action=application', true];
        yield 'project targets' => ['/deploy/project/1/targets', true];
        yield 'project targets, query route' => ['/?controller=DeployTargetController&action=index&plugin=Deploy&project_id=1', true];
        yield 'deploy settings lists the checks itself' => ['/deploy/settings', false];
        yield 'dashboard' => ['/', false];
        yield 'board' => ['/?controller=BoardViewController&action=show&project_id=1', false];
        yield 'task' => ['/?controller=TaskViewController&action=show&task_id=1', false];
    }

    public function testNoticeOnlyFlagsConnectionsWithoutAPassingCheck(): void
    {
        $this->bootPage('/?controller=ConfigController&action=index');
        $this->signIn('admin');
        $this->container['vaultSecrets'] = new \stdClass();
        $this->container['foremanRegistry'] = new \stdClass();
        $connections = $this->container['deployConnections'];
        $prior = getenv('DEPLOY_SEAL_KEY_FILE');
        putenv('DEPLOY_SEAL_KEY_FILE='.__FILE__);
        try {
            $checks = new SetupChecks($this->container);
            $this->assertSame('warn', $checks->all()['connections']);
            $this->assertStringNotContainsString('deploy-setup-notice', $this->container['helper']->hook->render('template:layout:top'));
            $id = $connections->create([
                'name' => 'Local',
                'base_url' => 'https://dokploy.example',
                'vault_ref' => 'vault://1/api_key',
            ], (int) $this->container['userSession']->getId());
            $connections->recordCheck($id, 'unauthorized', null);
            $this->assertSame('fail', $checks->all()['connections']);
            $this->assertStringContainsString('deploy-setup-notice', $this->container['helper']->hook->render('template:layout:top'));

            $connections->recordCheck($id, 'warn_owner_key', null);
            $this->assertSame([
                'vault' => 'ok', 'foreman' => 'ok', 'seal_key' => 'ok',
                'sodium' => 'ok', 'connections' => 'warn',
            ], $checks->all());
            $this->assertStringNotContainsString('deploy-setup-notice', $this->container['helper']->hook->render('template:layout:top'));
            $connections->recordCheck($id, 'ok', null);
            $this->assertSame('ok', $checks->all()['connections']);
        } finally {
            putenv($prior === false ? 'DEPLOY_SEAL_KEY_FILE' : 'DEPLOY_SEAL_KEY_FILE='.$prior);
        }
    }
}
