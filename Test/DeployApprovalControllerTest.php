<?php

namespace Kanboard\Plugin\Deploy\Test;

use DOMDocument;
use DOMXPath;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Totp;
use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use ReflectionProperty;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/DeployPageTestCase.php';
require_once __DIR__.'/FakeTransport.php';

final class DeployApprovalControllerTest extends DeployPageTestCase
{
    private const NOW = 1764000000;
    private const PASSWORD = 'local-approval-password';
    private const WRONG_PASSWORD = 'mistyped-approval-password';
    private const OTP_SECRET = 'JBSWY3DPEHPK3PXP';
    private const OLD_VALUE = 'old-approval-env-value';
    private const NEW_VALUE = 'new-approval-env-value';
    private const SEALED = 'unreadable-sealed-values';

    protected int $task;
    protected int $target;
    protected FakeTransport $transport;
    protected object $keySource;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPage();
        $this->container['route']->addRoute('task/:task_id', 'TaskViewController', 'show');
        $this->transport = new FakeTransport();
        $this->transport->replies['/api/application.one'] = ['env' => $this->currentEnv()];
        $this->container['deployBackends'] = new BackendRegistry($this->transport);
        $this->container['deployKeySource'] = $this->keySource = new class ($this->container['deployKeySource']) {
            public array $reads = [];

            public function __construct(private readonly object $source)
            {
            }

            public function key(string $ref, string $jobRef): string
            {
                $this->reads[] = [$ref, $jobRef];
                return $this->source->key($ref, $jobRef);
            }
        };
        $connection = $this->container['deployConnections']->create([
            'name' => 'Dokploy', 'base_url' => 'https://deploy.example.test', 'vault_ref' => 'vault://1/key',
        ], $this->userId('admin'));
        $this->container['deployConnections']->share($connection, $this->projectId());
        $this->target = (int) $this->container['db']->table('deploy_targets')->persist([
            'project_id' => $this->projectId(), 'connection_id' => $connection,
            'service_kind' => 'application', 'service_id' => 'app-<web>', 'environment_id' => 'env-1',
            'remote_project_id' => 'remote-1', 'label' => 'Production <web>', 'protected' => 1,
            'created_by' => $this->userId('admin'), 'created_at' => self::NOW,
        ]);
        $this->task = (int) $this->container['taskCreationModel']->create([
            'title' => 'Release site', 'project_id' => $this->projectId(),
        ]);
        $this->container['userModel']->update(['id' => $this->userId('manager'), 'password' => self::PASSWORD]);
    }

    public function testPendingEnvPageShowsStoredOperationsAndLocalStepUpForm(): void
    {
        $id = $this->pendingEnv();
        $this->container['userModel']->update(['id' => $this->userId('member'), 'username' => 'requester <dev>']);

        [$status, $body] = $this->page($id);
        $this->assertSame(200, $status);
        $this->assertApprovalHeaders();
        $xpath = $this->xpath($body);
        $this->assertSame("Approve deploy request $id", $xpath->evaluate('normalize-space(//section[@class="deploy-approval"]//h2)'));
        foreach (['Production &lt;web&gt;', 'app-&lt;web&gt;', 'application', 'env', 'requester &lt;dev&gt;'] as $text) {
            $this->assertStringContainsString($text, $body);
        }
        foreach ([self::NOW, self::NOW + 86400] as $time) {
            $this->assertSame(1, $xpath->query('//time[@datetime="'.gmdate(DATE_ATOM, $time).'"]')->length);
        }
        $this->assertSame(1, $xpath->query('//section[@class="deploy-approval"]//a[@href="/task/'.$this->task.'#deploy"]')->length);
        foreach (['<code>TOKEN</code>: set', '<code>EXTRA</code>: set', '<code>LEGACY</code>: unset'] as $operation) {
            $this->assertStringContainsString($operation, $body);
        }
        $diffForm = $xpath->query('//form[contains(@action, "action=diff")]')->item(0);
        $this->assertNotNull($diffForm);
        $this->assertSame('post', $diffForm->getAttribute('method'));
        $this->assertSame(parse_url($this->path($id, 'diff'), PHP_URL_QUERY), parse_url($diffForm->getAttribute('action'), PHP_URL_QUERY));
        $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $diffForm)->length);
        $form = $this->form($xpath)->item(0);
        $this->assertNotNull($form);
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertSame(parse_url($this->path($id, 'approve'), PHP_URL_QUERY), parse_url($form->getAttribute('action'), PHP_URL_QUERY));
        $this->assertSame(1, $xpath->query('.//input[@name="csrf_token"]', $form)->length);
        $this->assertSame(1, $xpath->query('.//input[@name="password" and @type="password" and not(@value)]', $form)->length);
        $this->assertSame(0, $xpath->query('.//input[@name="otp"]', $form)->length);
        $this->assertSame([], $this->keySource->reads);
        $this->assertSame([], $this->transport->requests);
        $this->assertPending($id);
    }

    public function testDiffPostReadsEnvOnceAndShowsMaskedChanges(): void
    {
        $id = $this->pendingEnv();
        $before = $this->request($id);
        [$status, $body] = $this->page($id, 'diff', post: []);

        $this->assertSame(200, $status);
        $this->assertApprovalHeaders();
        foreach (['~ TOKEN=••••', '+ EXTRA=••••', '- LEGACY'] as $line) {
            $this->assertStringContainsString($line, $body);
        }
        $this->assertSame(1, $this->form($this->xpath($body))->length);
        $this->assertSame($before, $this->request($id));
        $this->assertSame([['vault://1/key', 'deploy:target']], $this->keySource->reads);
        $this->assertSame([['GET', '/api/application.one', ['applicationId' => 'app-<web>']]], $this->transport->requests);
        $this->assertPending($id);
    }

    public function testDiffRejectsGetAndMissingOrWrongCsrfWithoutReadingEnv(): void
    {
        $id = $this->pendingEnv();
        foreach ([null, ['csrf_token' => null], ['csrf_token' => 'wrong-token']] as $post) {
            [$status] = $this->page($id, 'diff', post: $post);
            $this->assertSame(403, $status);
        }
        $this->assertSame([], $this->keySource->reads);
        $this->assertSame([], $this->transport->requests);
        $this->assertPending($id);
    }

    public function testEnrolledApproverGetsSixDigitFieldAndCanApproveWithIt(): void
    {
        $this->container['userModel']->update([
            'id' => $this->userId('manager'), 'twofactor_activated' => 1, 'twofactor_secret' => self::OTP_SECRET,
        ]);
        $id = $this->pendingDeploy();
        [$status, $body] = $this->page($id);
        $this->assertSame(200, $status);
        $this->assertSame(1, $this->xpath($body)->query('//input[@name="otp" and @pattern="[0-9]{6}" and @maxlength="6" and not(@value)]')->length);

        $this->page($id, 'approve', post: ['password' => self::PASSWORD]);
        $this->assertPending($id);

        $totp = new Totp();
        $otp = $totp->hotp($totp->base32Decode(self::OTP_SECRET), intdiv(time(), Totp::PERIOD));
        [$status, , $redirect, $success] = $this->page($id, 'approve', post: ['password' => self::PASSWORD, 'otp' => $otp]);
        $this->assertSame(302, $status);
        $this->assertSame('/task/'.$this->task, parse_url($redirect, PHP_URL_PATH));
        $this->assertSame('deploy', parse_url($redirect, PHP_URL_FRAGMENT));
        $this->assertStringContainsString('queued', $success);
        $this->assertSame('queued', $this->request($id)['status']);
        $this->assertSame($this->userId('manager'), (int) $this->request($id)['approved_by']);
        $this->assertSame(['/api/application.deploy'], array_column($this->transport->requests, 1));
    }

    public function testRefusalsHideFormOnGetAndCannotApproveOnPost(): void
    {
        $id = $this->pendingEnv('manager');
        foreach ([
            'manager' => [200, "You can't approve your own request."],
            'bot' => [200, "Agent accounts can't approve deploys."],
            'member' => [200, "Your project role can't do this."],
            'outsider' => [403, "You don't have access to this project."],
        ] as $user => [$expectedStatus, $message]) {
            foreach (['show' => null, 'diff' => [], 'approve' => ['password' => self::PASSWORD]] as $action => $post) {
                [$status, $body] = $this->page($id, $action, $user, $post);
                $this->assertSame($expectedStatus, $status);
                $this->assertStringContainsString($message, html_entity_decode($body, ENT_QUOTES, 'UTF-8'));
                $this->assertSame(0, $this->xpath($body)->query('//section[@class="deploy-approval"]//form')->length);
                if ($user === 'outsider') {
                    $this->assertStringNotContainsString('Production', $body);
                }
                $this->assertPending($id);
            }
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testApproverWithoutALocalPasswordSeesHintAndNoForm(): void
    {
        $id = $this->pendingDeploy();
        $this->container['db']->table('users')->eq('id', $this->userId('manager'))->update(['password' => '']);
        [$status, $body] = $this->page($id);

        $this->assertSame(200, $status);
        $this->assertStringContainsString(
            "Your account signs in without a Kanboard password, so it can't approve deploys.",
            html_entity_decode($body, ENT_QUOTES, 'UTF-8'),
        );
        $this->assertSame(0, $this->form($this->xpath($body))->length);
    }

    public function testOutsiderGetsSameResponseForMissingAndInaccessibleRequests(): void
    {
        $id = $this->pendingDeploy();
        [$existingStatus, $existingBody] = $this->page($id, user: 'outsider');
        [$missingStatus, $missingBody] = $this->page(999999, user: 'outsider');

        $this->assertSame(403, $existingStatus);
        $this->assertSame($existingStatus, $missingStatus);
        $logoutToken = '/(action=logout&amp;csrf_token=)[a-f0-9]{64}/';
        $this->assertSame(preg_replace($logoutToken, '$1', $existingBody), preg_replace($logoutToken, '$1', $missingBody));
    }

    public function testEndedAndLapsedRequestsShowStatusWithoutMutatingOnGet(): void
    {
        foreach (['withdrawn', 'refused', 'expired', 'pending_approval'] as $storedStatus) {
            $lapsed = $storedStatus === 'pending_approval';
            $id = $this->pendingDeploy();
            $this->container['db']->table('deploy_requests')->eq('id', $id)->update([
                'status' => $storedStatus,
                'expires_at' => $lapsed ? self::NOW : self::NOW + 86400,
            ]);
            $before = $this->request($id);
            [$status, $body] = $this->page($id);
            $visibleStatus = $lapsed ? 'expired' : $storedStatus;
            $this->assertSame(200, $status);
            $this->assertStringContainsString("Request $id is $visibleStatus", $body);
            $this->assertSame(0, $this->form($this->xpath($body))->length);
            $this->assertSame($before, $this->request($id));
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testUnavailableEnvDiffStillOffersStepUp(): void
    {
        $id = $this->pendingEnv();
        $this->transport->replies['/api/application.one'] = ['unexpected' => self::OLD_VALUE];
        [$status, $body] = $this->page($id, 'diff', post: []);

        $this->assertSame(200, $status);
        $this->assertStringContainsString('Environment diff unavailable.', $body);
        $this->assertSame(1, $this->form($this->xpath($body))->length);
        $this->assertPending($id);
    }

    public function testWrongPasswordRerendersWithFrozenFlash(): void
    {
        $id = $this->pendingDeploy();
        [$status, $body, $redirect] = $this->page($id, 'approve', post: [
            'password' => self::WRONG_PASSWORD, 'otp' => '802413',
        ]);

        $this->assertSame(200, $status);
        $this->assertApprovalHeaders();
        $this->assertNull($redirect);
        $this->assertStringContainsString('Password or 2FA code not accepted.', $body);
        $this->assertSame(1, $this->form($this->xpath($body))->length);
        $this->assertPending($id);
        $this->assertSame([], $this->transport->requests);
    }

    public function testInvalidServiceKindMakesDiffUnavailableAndKeepsApprovalForm(): void
    {
        $id = $this->pendingEnv();
        $this->container['db']->table('deploy_targets')->eq('id', $this->target)->update(['service_kind' => 'bogus']);

        [$status, $body] = $this->page($id, 'diff', post: []);

        $this->assertSame(200, $status);
        $this->assertStringContainsString('Environment diff unavailable.', $body);
        $this->assertSame(1, $this->form($this->xpath($body))->length);
        $this->assertPending($id);
    }

    public function testInFlightConflictLeavesRequestPending(): void
    {
        $id = $this->pendingDeploy();
        $busy = $this->pendingDeploy();
        $this->container['db']->table('deploy_requests')->eq('id', $busy)->update(['status' => 'running']);
        $before = $this->request($id);
        [, $body] = $this->page($id, 'approve', post: ['password' => self::PASSWORD]);

        $this->assertStringContainsString('A deploy is already running on this target.', $body);
        $this->assertSame($before, $this->request($id));
        $this->assertSame([], $this->transport->requests);
    }

    public function testApprovalReportsExpiryAndMappingChanges(): void
    {
        $expired = $this->pendingDeploy();
        $changed = $this->pendingDeploy();
        $this->container['db']->table('deploy_requests')->eq('id', $expired)->update(['expires_at' => self::NOW]);
        $this->container['db']->table('deploy_targets')->eq('id', $this->target)->update(['service_id' => 'app-replacement']);
        foreach ([
            $expired => ['expired', 'This request has expired.'],
            $changed => ['refused', 'The target changed since this request, so it was refused.'],
        ] as $id => [$ended, $message]) {
            [, $body] = $this->page($id, 'approve', post: ['password' => self::PASSWORD]);
            $this->assertStringContainsString($message, $body);
            $this->assertStringContainsString("Request $id is $ended", $body);
            $this->assertSame(0, $this->form($this->xpath($body))->length);
            $this->assertSame($ended, $this->request($id)['status']);
        }
        $this->assertSame([], $this->transport->requests);
    }

    public function testGetAndMissingOrWrongCsrfCannotApprove(): void
    {
        $id = $this->pendingDeploy();
        $before = $this->request($id);
        foreach ([null, ['csrf_token' => null], ['csrf_token' => 'wrong-token']] as $post) {
            $path = $this->path($id, 'approve');
            if ($post === null) {
                $path .= '&password='.self::PASSWORD;
            } else {
                $post['password'] = self::PASSWORD;
            }
            [$status] = $this->page($id, 'approve', post: $post, path: $path);
            $this->assertSame(403, $status);
            $this->assertSame($before, $this->request($id));
        }
        $this->assertSame([], $this->transport->requests);
    }

    private function pendingDeploy(string $requester = 'member'): int
    {
        return $this->container['deployRequestService']->run($this->userId($requester), $this->task, $this->target, false)['request_id'];
    }

    private function pendingEnv(string $requester = 'member'): int
    {
        return $this->container['deployRequests']->create([
            'task_id' => $this->task, 'project_id' => $this->projectId(), 'target_id' => $this->target,
            'action' => 'env', 'requested_by' => $this->userId($requester), 'via' => 'web',
            'status' => 'pending_approval', 'expires_at' => self::NOW + 86400,
            'env_keys' => json_encode(EnvDiff::keys(['TOKEN' => self::NEW_VALUE, 'EXTRA' => self::NEW_VALUE], ['LEGACY'])),
            'env_base_hash' => EnvDiff::hash($this->currentEnv()), 'sealed_values' => self::SEALED,
        ]);
    }

    private function userId(string $name): int
    {
        return (int) $this->container['userModel']->getByUsername($name)['id'];
    }

    private function currentEnv(): string
    {
        return 'TOKEN='.self::OLD_VALUE."\nLEGACY=".self::OLD_VALUE;
    }

    private function request(int $id): array
    {
        // Postgres returns BYTEA as a stream; read it so two snapshots compare by value.
        return array_map(
            static fn (mixed $value): mixed => is_resource($value) ? stream_get_contents($value) : $value,
            $this->container['deployRequests']->getById($id),
        );
    }

    private function assertPending(int $id): void
    {
        $this->assertSame('pending_approval', $this->request($id)['status']);
        $this->assertNull($this->request($id)['approved_by']);
    }

    private function assertApprovalHeaders(): void
    {
        $headers = (new ReflectionProperty(Response::class, 'httpHeaders'))->getValue($this->container['response']);
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null);
        $this->assertSame('DENY', $headers['X-Frame-Options'] ?? null);
        $this->assertStringContainsString("frame-ancestors 'none'", $headers['Content-Security-Policy'] ?? '');
    }

    private function path(int $id, string $action): string
    {
        return "/?controller=DeployApprovalController&action=$action&plugin=Deploy&request_id=$id";
    }

    private function page(int $id, string $action = 'show', string $user = 'manager', ?array $post = null, ?string $path = null): array
    {
        $this->container['memoryCache']->flush();
        [$status, $body, $redirect] = $this->dispatch($path ?? $this->path($id, $action), $user, $post);
        $success = $this->container['flash']->getMessage('success');
        $failure = $this->container['flash']->getMessage('failure');
        foreach (array_filter([
            self::PASSWORD, self::WRONG_PASSWORD, self::OTP_SECRET, $post['otp'] ?? null,
            self::OLD_VALUE, self::NEW_VALUE, self::SEALED, EnvDiff::hash($this->currentEnv()), EnvDiff::hash(self::NEW_VALUE),
            'test-key-0123456789abcdef',
        ]) as $secret) {
            foreach ([$body, $success, $failure] as $output) {
                $this->assertStringNotContainsString($secret, $output);
            }
        }
        return [$status, $body, $redirect, $success];
    }

    private function xpath(string $body): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML($body, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function form(DOMXPath $xpath): \DOMNodeList
    {
        return $xpath->query('//section[@class="deploy-approval"]//form[contains(@action, "action=approve")]');
    }
}
