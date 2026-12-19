<?php
// A stand-in for Dokploy, run by mcp.sh with `php -S` on the container's loopback. It answers only the procedures Deploy
// calls, keeps its state in one file, and echoes an env value into build logs so the test can check the scrubber.
// (Deploy refuses any reply that holds its key.) Deploys of app-slow stay running; every other deploy is done at once.
$file = getenv('FAKE_STATE');
$key = getenv('FAKE_KEY');
$planted = getenv('FAKE_VALUE');
$state = is_file($file) ? json_decode(file_get_contents($file), true) : ['vars' => ['app-web' => 'OLD='.$planted], 'runs' => [], 'posts' => []];
header('Content-Type: application/json');
if (!hash_equals($key, $_SERVER['HTTP_X_API_KEY'] ?? '')) {
    http_response_code(401);
    exit('{}');
}
$procedure = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$body = json_decode(file_get_contents('php://input') ?: '[]', true);
$app = $body['applicationId'] ?? $_GET['applicationId'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $state['posts'][] = $procedure;
}
$reply = true;
switch ($procedure) {
    case 'settings.getDokployVersion':
        $reply = 'v0.30.1';
        break;
    case 'user.get':
        $reply = ['role' => 'member'];
        break;
    case 'project.all':
        $service = static fn (string $id): array => ['applicationId' => $id, 'name' => ucfirst(substr($id, 4)).' service'];
        $reply = [['projectId' => 'p1', 'name' => 'Shop', 'environments' => [[
            'environmentId' => 'prod', 'name' => 'Production', 'applications' => array_map($service, ['app-web', 'app-slow']), 'compose' => [],
        ]]]];
        break;
    case 'application.one':
        $reply = ['env' => $state['vars'][$app] ?? ''];
        break;
    case 'application.saveEnvironment':
        $state['vars'][$app] = $body['env'];
        break;
    case 'application.deploy':
    case 'application.redeploy':
        array_unshift($state['runs'], [
            'deploymentId' => 'run-'.(count($state['runs']) + 1), 'app' => $app, 'title' => $body['title'],
            'status' => $app === 'app-slow' ? 'running' : 'done', 'createdAt' => gmdate(DATE_ATOM),
        ]);
        break;
    case 'deployment.all':
        $reply = array_values(array_filter($state['runs'], static fn (array $run): bool => $run['app'] === $app));
        break;
    case 'deployment.readLogs':
        $reply = "building\nvalue $planted\nfinished\n";
        break;
    case 'application.cleanQueues':
    case 'application.killBuild':
    case 'deployment.killProcess':
        break;
    default:
        http_response_code(404);
}
file_put_contents($file, json_encode($state), LOCK_EX);
echo json_encode($reply);
