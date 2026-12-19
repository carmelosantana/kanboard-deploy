// Launched by mcp.sh against a new loopback fixture. Never print a token or a planted value.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const origin = 'http://127.0.0.1:' + Number(process.argv[2]);
const {ids, tokens, planted} = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const container = process.argv[4];
const OURS = ['deploy_env', 'deploy_read', 'deploy_write'];
const bodies = [];
let id = 0;

async function rpc(who, method, params) {
    const response = await fetch(origin + '/mcp', {
        method:'POST', redirect:'manual',
        headers:{Authorization:'Bearer ' + tokens[who], 'Content-Type':'application/json', Accept:'application/json, text/event-stream'},
        body:JSON.stringify({jsonrpc:'2.0', id:++id, method, params})
    });
    const text = await response.text();
    bodies.push(text);
    assert.equal(response.status, 200, `${who} ${method}`);
    return JSON.parse(text);
}
const listed = async who => (await rpc(who, 'tools/list', {})).result.tools.filter(tool => OURS.includes(tool.name));
const call = (who, name, args) => rpc(who, 'tools/call', {name, arguments:args});
async function ok(who, name, args) {
    const reply = await call(who, name, args);
    assert.ok(reply.result && !reply.result.isError, `${who} ${name} ${args.action}: ${JSON.stringify(reply.error ?? reply.result)}`);
    const text = reply.result.content[0].text;
    try { return JSON.parse(text); } catch { return text; }
}
async function refused(who, name, args, pattern) {
    const reply = await call(who, name, args);
    assert.ok(reply.error || reply.result.isError, `${who} ${name} ${args.action} was not refused`);
    const text = JSON.stringify(reply.error ?? reply.result);
    assert.match(text, pattern, `${who} ${name} ${args.action}`);
    return text;
}
const exec = (...args) => execFileSync('docker', ['exec', '-u', 'nginx', container, ...args],
    {encoding:'utf8', maxBuffer:1 << 28, stdio:['ignore', 'pipe', 'ignore']}); // Debug logging goes to stderr.
const kanboard = php => exec('php', '-r', "require '/var/www/app/app/common.php';" + php);
const dokploy = () => JSON.parse(exec('cat', '/tmp/dokploy.json'));
const unprotect = target => kanboard(`$container['deployTargets']->setProtected(${Number(target)}, false, 1);`);

// A person's browser session.
async function signIn(username) {
    const jar = new Map();
    const visit = async (path, form) => {
        const response = await fetch(new URL(path, origin), {
            method:form ? 'POST' : 'GET', redirect:'manual', body:form && new URLSearchParams(form),
            headers:{Cookie:[...jar].map(([k, v]) => `${k}=${v}`).join('; ')}
        });
        for (const cookie of response.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar.set(key, value);
        }
        return {status:response.status, body:await response.text()};
    };
    const csrf = html => html.match(/name="csrf_token" value="([^"]+)"/)[1];
    const login = await visit('/?controller=AuthController&action=login');
    await visit('/?controller=AuthController&action=check', {csrf_token:csrf(login.body), username, password:'fixture-' + username});
    return {visit, csrf};
}

// tools/list, before and after the first connection
assert.deepEqual(await listed('agent'), []);
kanboard(`$connect = function (string $name, int $project) use ($container) {
    $id = $container['deployConnections']->create(['name' => $name, 'base_url' => 'http://127.0.0.1:3999',
        'allow_private' => 1, 'vault_ref' => 'vault://${Number(ids.entry)}/password'], 1);
    $container['deployConnections']->share($id, $project);
};
$connect('Main server', ${Number(ids.project)});
$connect('Hidden server', ${Number(ids.foreign)});`);
const tools = Object.fromEntries((await listed('agent')).map(tool => [tool.name, tool]));
assert.deepEqual(Object.keys(tools).sort(), OURS);
const sizes = OURS.map(name => Buffer.byteLength(JSON.stringify(tools[name].inputSchema)));
assert.ok(Math.max(...sizes) < 5000, `schemas are ${sizes} bytes`);
assert.deepEqual(OURS.map(name => tools[name].annotations.title), ['Deploy environment variables', 'Deploy status and targets', 'Deploy run and cancel']);
assert.equal(tools.deploy_env.annotations.destructiveHint, true);
assert.ok(tools.deploy_env.inputSchema.required.includes('confirm'));
assert.equal(tools.deploy_read.annotations.readOnlyHint, true);
assert.deepEqual(await listed('agentRead'), []);
for (const name of OURS) await refused('agentRead', name, {action:'targets', project_id:ids.project}, /unknown tool/i);
console.log(`PASS tools/list: none without a connection, three for a write token (schemas ${sizes} bytes), none for a read token`);

// connections, services, add_target
const project_id = ids.project, task_id = ids.task;
const {connections} = await ok('agent', 'deploy_read', {action:'connections', project_id});
assert.deepEqual(connections, [{id:connections[0].id, name:'Main server', last_check_status:null}]);
const connection_id = connections[0].id;
const page = await ok('agent', 'deploy_read', {action:'services', project_id, connection_id, limit:1});
assert.equal(page.next_offset, 1);
const {services:[slow]} = await ok('agent', 'deploy_read', {action:'services', project_id, connection_id, offset:1});
const [web] = page.services;
assert.deepEqual([web.service_id, slow.service_id], ['app-web', 'app-slow']);
const add = service => ({action:'add_target', project_id, connection_id, service_kind:service.service_kind,
    service_id:service.service_id, environment_id:service.environment_id, label:service.service_name});
const added = await ok('agent', 'deploy_write', add(web));
assert.equal(added.protected, true);
const target_id = added.target_id;
assert.deepEqual((await ok('viewer', 'deploy_read', {action:'targets', project_id})).targets.map(t => [t.id, t.protected]), [[target_id, true]]);
await refused('agent', 'deploy_write', {...add(web), connection_id:connection_id + 1}, /connection_not_shared/);
await refused('agent', 'deploy_write', {...add(web), service_kind:'database'}, /service_kind|enum|one of/i);
for (const who of ['viewer', 'member', 'outsider']) {
    await refused(who, 'deploy_read', {action:'connections', project_id}, /Access denied/);
    await refused(who, 'deploy_read', {action:'services', project_id, connection_id}, /Access denied/);
    await refused(who, 'deploy_write', add(slow), /Access denied/);
}
console.log('PASS connections, services and add_target: managers only, new targets are protected');

// run on a protected target, a lost reply, and a person's approval
const run = await ok('agent', 'deploy_write', {action:'run', task_id, target_id});
assert.equal(run.status, 'pending_approval');
const request_id = run.request_id;
const again = await ok('agent', 'deploy_read', {action:'request', request_id});
assert.deepEqual([again.approve_url, again.expires_at], [run.approve_url, run.expires_at]);
assert.deepEqual((await ok('agent', 'deploy_read', {action:'requests', task_id, status:'pending_approval'})).requests.map(r => r.id), [request_id]);
await refused('agent', 'deploy_write', {action:'approve', request_id}, /action|enum|one of/i);
assert.equal(dokploy().runs.length, 0);
const lead = await signIn('lead');
const form = await lead.visit(run.approve_url);
assert.equal(form.status, 200);
const approve = run.approve_url.replace('action=show', 'action=approve');
await lead.visit(approve, {csrf_token:lead.csrf(form.body), password:'wrong'});
assert.equal((await ok('agent', 'deploy_read', {action:'request', request_id})).status, 'pending_approval');
await lead.visit(approve, {csrf_token:lead.csrf((await lead.visit(run.approve_url)).body), password:'fixture-lead'});
const finished = await ok('agent', 'deploy_read', {action:'request', request_id});
assert.equal(finished.error_code, null);
assert.deepEqual([finished.status, finished.approved_by, finished.approve_url], ['done', ids.lead, undefined]);
const log = await ok('viewer', 'deploy_read', {action:'log', request_id});
assert.match(log, /building\nvalue \[redacted\]\nfinished/);
assert.equal(dokploy().runs.length, 1);
console.log('PASS run: pending, link recovered, approved by a person with a password, done, log scrubbed');

// A manager cannot clear the protection by removing the target.
const targets = await lead.visit(added.targets_url);
await lead.visit(`/?controller=DeployTargetController&action=remove&plugin=Deploy&project_id=${project_id}&target_id=${target_id}`,
    {csrf_token:lead.csrf(targets.body)});
assert.deepEqual((await ok('lead', 'deploy_read', {action:'targets', project_id})).targets.map(t => [t.id, t.protected]), [[target_id, true]]);
console.log('PASS a manager cannot remove a protected target on the page');

// env names and changes
await refused('viewer', 'deploy_read', {action:'env_keys', target_id}, /role/);
await refused('outsider', 'deploy_read', {action:'env_keys', target_id}, /project/);
assert.deepEqual(await ok('member', 'deploy_read', {action:'env_keys', target_id}), ['OLD']);
const change = {action:'change', task_id, target_id, set:['MODE=live=1'], unset:['OLD']};
await refused('member', 'deploy_env', change, /confirm/);
await refused('member', 'deploy_env', {...change, confirm:String(target_id + 1)}, /confirm/);
const confirm = String(target_id);
await refused('viewer', 'deploy_env', {...change, confirm}, /Access denied/);
for (const secret of [{set:['API_KEY=DeployCanarySet']}, {set:['DATABASE_URL=postgres://app:DeployCanarySet@db/app']}, {unset:['DB_PASSWORD']}]) {
    const text = await refused('member', 'deploy_env', {action:'change', task_id, target_id, confirm, ...secret}, /looks like a credential/);
    assert.ok(text.includes('controller=DeployTaskController'));
}
const pending = await ok('member', 'deploy_env', {...change, confirm});
assert.equal(pending.status, 'pending_approval');
await refused('agent', 'deploy_write', {action:'withdraw', request_id:pending.request_id}, /own_request_only/);
assert.equal((await ok('member', 'deploy_write', {action:'withdraw', request_id:pending.request_id})).status, 'withdrawn');
assert.ok(!dokploy().posts.includes('application.saveEnvironment'));
unprotect(target_id);
assert.equal((await ok('member', 'deploy_env', {...change, confirm})).status, 'done');
assert.equal(dokploy().vars['app-web'], 'MODE=live=1');
console.log('PASS deploy_env: confirm, credentials refused with the page, pending then withdrawn, applied when unprotected');

// cancel
const slowTarget = (await ok('agent', 'deploy_write', add(slow))).target_id;
unprotect(slowTarget);
const active = await ok('member', 'deploy_write', {action:'run', task_id, target_id:slowTarget, redeploy:true});
assert.equal(active.status, 'queued');
assert.equal((await ok('member', 'deploy_read', {action:'request', request_id:active.request_id})).status, 'running');
await refused('member', 'deploy_write', {action:'run', task_id, target_id:slowTarget}, /in_flight/);
await refused('viewer', 'deploy_write', {action:'cancel', request_id:active.request_id}, /role/);
await refused('outsider', 'deploy_write', {action:'cancel', request_id:active.request_id}, /project/);
assert.equal((await ok('member', 'deploy_write', {action:'cancel', request_id:active.request_id})).status, 'cancelled');
assert.ok(dokploy().posts.includes('application.killBuild'));
for (const args of [{action:'targets', project_id}, {action:'requests', project_id}, {action:'request', request_id}, {action:'log', request_id}]) {
    await refused('outsider', 'deploy_read', args, /Access denied|not_permitted|project/);
}
console.log('PASS cancel, in_flight, and an outsider refused everywhere');

// Nothing Deploy must keep appears in a reply, the database or the log.
const replies = bodies.join('\n');
for (const value of [...planted, '127.0.0.1:3999', 'vault://', 'DeployCanarySet']) assert.ok(!replies.includes(value), 'a reply holds a planted value');
const data = exec('cat', '/var/www/app/data/db.sqlite');
const logs = execFileSync('sh', ['-c', 'docker logs "$0" 2>&1', container], {encoding:'utf8', maxBuffer:1 << 28});
for (const value of [...planted, 'DeployCanarySet']) {
    assert.ok(!data.includes(value), 'the database holds a planted value');
    assert.ok(!logs.includes(value), 'the log holds a planted value');
}
assert.ok(!/refused provider Deploy|deploy_\w+ publishes a/.test(logs));
console.log(`PASS ${bodies.length} replies, the database and the debug log hold no key, URL, reference or env value`);
