#!/usr/bin/env bash
# KB_IMAGE=<local Kanboard image with sodium> bash Test/e2e/mcp.sh /path/to/McpServer /path/to/Vault /path/to/Agents [/path/to/Deploy]
# Calls every Deploy MCP tool over HTTP on a throwaway container. Deploy talks to fake-dokploy.php on the container's
# loopback, never to a real server. Pass an unpacked release zip as the last argument to test what ships; the default is
# this checkout. The plugins (McpServer 0.7.0 or later) are mounted read-only.
# Needs the suite's testing/entrypoint-dev.sh, Docker and Node 20+. Set PLUGINS to the suite root if this checkout is not
# directly inside it. PORT picks the loopback port, SUBNET (for example 10.213.92.0/24) a private network for when
# Docker's address pools are full.
set -euo pipefail
mcp=$(cd "${1:?Pass the McpServer directory}" && pwd)
vault=$(cd "${2:?Pass the Vault directory}" && pwd)
agents=$(cd "${3:?Pass the Agents directory}" && pwd)
deploy=$(cd "${4:-$(dirname "$0")/../..}" && pwd)
cd "$(dirname "$0")/../.."
name=deploy-mcp-e2e-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
free_port() {
    for port in $(seq 18200 18299); do
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo 'No free port in 18200-18299' >&2; return 1
}
port=${PORT:-$(free_port)}
network=()
if [[ -n "${SUBNET:-}" ]]; then
    docker network create --subnet "$SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi
random() { head -c 24 /dev/urandom | base64 | tr -d '/+=\n'; }
planted=(-e FAKE_KEY="DeployCanaryKey$(random)" -e FAKE_VALUE="DeployCanaryValue$(random)")
# Debug logging (to the container log), so the search for leaked values sees the most Kanboard ever logs.
docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$port:80" -e DEBUG=true \
    -v "$name:/var/www/app/data" --tmpfs /var/www/app/plugins:mode=0777 \
    --tmpfs /srv/vault:uid=100,gid=101,mode=0700 --tmpfs /srv/deploy:uid=100,gid=101,mode=0700 \
    -v "$mcp:/var/www/app/plugins/McpServer:ro" \
    -v "$vault:/var/www/app/plugins/Vault:ro" \
    -v "$agents:/var/www/app/plugins/Agents:ro" \
    -v "$deploy:/var/www/app/plugins/Deploy:ro" \
    -v "$PWD/Test/e2e/fake-dokploy.php:/srv/fake-dokploy.php:ro" \
    -v "${PLUGINS:-$(dirname "$PWD")}/testing/entrypoint-dev.sh:/tmp/deploy-entry.sh:ro" \
    --entrypoint /bin/bash "${KB_IMAGE:?Choose a local Kanboard image}" /tmp/deploy-entry.sh >/dev/null
curl -fsS --retry 60 --retry-delay 1 --retry-connrefused --retry-all-errors "http://127.0.0.1:$port/mcp/health"
echo
docker exec -d -u nginx "${planted[@]}" -e FAKE_STATE=/tmp/dokploy.json "$name" php -S 127.0.0.1:3999 /srv/fake-dokploy.php
# Both key files live outside the data directory, as the READMEs ask.
docker exec -i -u nginx "$name" sh -c 'cat > /var/www/app/data/config.php' <<'PHP'
<?php
define('VAULT_SERVER_KEY_FILE', '/srv/vault/server.key');
putenv('DEPLOY_SEAL_KEY_FILE=/srv/deploy/seal.key');
PHP
umask 077
docker exec -i -u nginx -e BOARD_URL="http://127.0.0.1:$port/" "${planted[@]}" "$name" php \
    >"$work/fixture.json" 2>"$work/seed.log" <<'PHP' || { grep -hv '\[debug\]' "$work/seed.log" "$work/fixture.json" | tail -n 20 >&2; exit 1; }
<?php
require '/var/www/app/app/common.php';
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Agents\Model\AgentProvisioner;
use Kanboard\Plugin\McpServer\Auth\TokenStore;
use Kanboard\Plugin\Vault\Crypto\{Kdf, Wraps};
use Kanboard\Plugin\Vault\Model\{GrantModel, ObjectStore, PrincipalModel, ServerPrincipal, VaultDb, VaultSettings};

$container['configModel']->save(['application_url' => getenv('BOARD_URL')]);
// The Dokploy key goes into Vault, shared with Deploy only.
$phrase = bin2hex(random_bytes(16));
(new PrincipalModel($container))->enrolHuman(1, $phrase);
$db = new VaultDb($container);
$principal = $db->fetchOne('SELECT public_key FROM vault_principals WHERE user_id = 1');
$wrap = $db->fetchOne("SELECT * FROM vault_wraps WHERE user_id = 1 AND method = 'passphrase'");
$kek = Kdf::kek(Kdf::argon2id($phrase, base64_decode($wrap['kdf_salt']), (int) $wrap['kdf_ops'], (int) $wrap['kdf_mem']), 'passphrase');
$sk = Wraps::unwrap($wrap, $kek, base64_decode($principal['public_key']));
(new ServerPrincipal($container))->enable(1);
// This script makes more calls in a minute than Vault's default of 10 reads in a burst allows.
foreach (['vault_server_rate_max' => '1000', 'vault_server_burst_max' => '100'] as $setting => $value) {
    (new VaultSettings($container))->set($setting, $value, 1);
}
$store = new ObjectStore($container);
$entry = $store->createEntry(1, $store->createGroup(1, null, ['name' => 'Servers']), ['title' => 'Dokploy', 'password' => getenv('FAKE_KEY')]);
(new GrantModel($container))->grantServer(1, $entry, ['Deploy'], ['password'], 1000, 100, $sk);

$users = $container['userModel'];
$roles = $container['projectUserRoleModel'];
$project = $container['projectModel']->create(['name' => 'Shop']);
$foreign = $container['projectModel']->create(['name' => 'Elsewhere']);
$ids = ['lead' => $users->create(['username' => 'lead', 'password' => 'fixture-lead'])];
$ids['agent'] = (new AgentProvisioner($container))->create($ids['lead'], 'codex', issueApiToken: false)['agent_user_id'];
foreach (['member', 'viewer', 'outsider'] as $name) {
    $ids[$name] = $users->create(['username' => $name, 'password' => 'fixture-'.$name]);
}
// The agent holds the highest project role, so what it cannot do is refused for what it is.
foreach (['lead' => 'manager', 'agent' => 'manager', 'member' => 'member', 'viewer' => 'viewer'] as $name => $role) {
    $roles->addUser($project, $ids[$name], 'project-'.$role);
}
$roles->addUser($foreign, $ids['outsider'], Role::PROJECT_MANAGER);
$task = $container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Ship it']);

$tokens = new TokenStore($container['db']);
$issued = [];
foreach ($ids as $name => $id) {
    $issued[$name] = $users->getById($id)['username'].':'.$tokens->issue($id, $name, 'write', null)['token'];
}
$issued['agentRead'] = $users->getById($ids['agent'])['username'].':'.$tokens->issue($ids['agent'], 'read', 'read', null)['token'];
echo json_encode(['ids' => $ids + compact('project', 'foreign', 'task', 'entry'), 'tokens' => $issued,
    'planted' => [getenv('FAKE_KEY'), getenv('FAKE_VALUE')]], JSON_THROW_ON_ERROR);
PHP
node Test/e2e/mcp.mjs "$port" "$work/fixture.json" "$name"
