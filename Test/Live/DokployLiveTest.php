<?php

namespace Kanboard\Plugin\Deploy\Test\Live;

use Kanboard\Plugin\Deploy\Backend\BackendRegistry;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';

/**
 * Opt-in end-to-end check against a real Dokploy (see Test/Live/README.md). Skipped unless
 * DEPLOY_LIVE_URL and DEPLOY_LIVE_KEY_FILE are set. The key is read from the file and never printed.
 */
class DokployLiveTest extends Base
{
    public function testDeployWhoamiEndToEnd(): void
    {
        $url = getenv('DEPLOY_LIVE_URL') ?: '';
        $keyFile = getenv('DEPLOY_LIVE_KEY_FILE') ?: '';
        if ($url === '' || $keyFile === '') {
            $this->markTestSkipped('DEPLOY_LIVE_URL and DEPLOY_LIVE_KEY_FILE not set');
        }
        $this->assertFileIsReadable($keyFile, 'DEPLOY_LIVE_KEY_FILE is not readable');
        $key = '';
        foreach (file($keyFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'API_KEY=')) {
                $key = trim(substr($line, 8), " \"'");
            }
        }
        $this->assertNotSame('', $key, 'no API_KEY= line in the key file');

        $backend = (new BackendRegistry())->get('dokploy', ['base_url' => $url, 'allow_private' => 1], $key);

        $check = $backend->check();
        $this->assertNotNull($check->version, 'Dokploy version unreadable');
        $this->assertTrue(version_compare($check->version, '0.30.0', '>='), 'Dokploy older than 0.30.0');

        $target = null;
        foreach ($backend->tree()->entries as $entry) {
            if ($entry['service_kind'] === 'application' && $entry['service_name'] === 'whoami') {
                $target = $entry;
            }
        }
        $this->assertNotNull($target, 'no application named whoami; see Test/Live/README.md');

        $token = 'kb-deploy:0:'.bin2hex(random_bytes(8));
        $backend->deploy($target, $token);

        $run = null;
        $deadline = microtime(true) + 120;
        while (microtime(true) < $deadline) {
            $run = $backend->findRun($target, $token);
            if ($run !== null && in_array($run->status, ['done', 'error', 'cancelled'], true)) {
                break;
            }
            sleep(3);
        }
        $this->assertNotNull($run, 'deploy run never appeared under its title token');
        $this->assertSame('done', $run->status);

        $log = $backend->log($run->id, 50);
        $this->assertNotSame('', $log);
        $this->assertStringNotContainsString($key, $log);
        fwrite(STDERR, sprintf("\nlive: dokploy %s, run %s %s, log %d bytes\n", $check->version, $run->id, $run->status, strlen($log)));
    }
}
