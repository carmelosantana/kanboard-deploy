<?php

$directory = getenv('DEPLOY_STUB_DIRECTORY');
$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

header('Content-Type: application/json');
switch ($path) {
    case '/ok-json':
        file_put_contents($directory.'/header', hash('sha256', $key));
        echo json_encode(['ok' => true, 'query' => $_GET]);
        break;
    case '/post-json':
        echo file_get_contents('php://input');
        break;
    case '/empty':
        http_response_code(204);
        break;
    case '/html':
        header('Content-Type: text/html');
        echo '<p>Unexpected HTML</p>';
        break;
    case '/redirect':
        header('Location: /leak', true, 302);
        break;
    case '/leak':
        touch($directory.'/leak');
        echo '{}';
        break;
    case '/401':
    case '/403':
    case '/429':
        http_response_code((int) ltrim($path, '/'));
        break;
    case '/500-big':
        http_response_code(500);
        echo "\033[31m".$key."\033[0m".str_repeat('x', 20 * 1024);
        break;
    case '/500-boundary':
    case '/500-json-key':
    case '/500-rawurl-key':
    case '/500-form-key':
        http_response_code(500);
        $echoedKey = match ($path) {
            '/500-json-key' => substr(json_encode($key, JSON_THROW_ON_ERROR), 1, -1),
            '/500-rawurl-key' => rawurlencode($key),
            '/500-form-key' => urlencode($key),
            default => $key,
        };
        echo str_repeat('x', 8192 - 12).$echoedKey.str_repeat('x', 8192);
        break;
    case '/slow':
        sleep(10);
        echo '{}';
        break;
    case '/huge':
        echo '"'.str_repeat('x', 5 * 1024 * 1024).'"';
        break;
    case '/echo-key':
        // Encode a character to ensure the transport checks the decoded value.
        echo '["\u'.sprintf('%04x', ord($key[0])).substr($key, 1).'"]';
        break;
    default:
        http_response_code(404);
}
