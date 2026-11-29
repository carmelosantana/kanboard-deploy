<?php

// The CLI fixture controls HTTP framing directly.
if (PHP_SAPI === 'cli') {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    if ($listener === false) {
        exit(1);
    }
    fwrite(STDOUT, stream_socket_get_name($listener, false)."\n");
    $client = stream_socket_accept($listener, 5);
    if ($client === false) {
        exit(1);
    }
    if ($argv[1] === 'silent-tls') {
        sleep(5);
        exit;
    }
    stream_set_timeout($client, 2);
    if ($argv[1] === 'tls') {
        stream_context_set_options($client, ['ssl' => ['local_cert' => $argv[2], 'local_pk' => $argv[3]]]);
        if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
            exit;
        }
    }
    while (($line = fgets($client)) !== false && $line !== "\r\n") {
    }
    if ($argv[1] === 'tls') {
        fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 11\r\n\r\n{\"ok\":true}");
        exit;
    }
    if ($argv[1] === 'chunked') {
        fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n"
            ."HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n"
            ."5;stub=yes\r\n{\"ok\"\r\n6\r\n:true}\r\n0\r\nX-Stub: done\r\n\r\n");
        exit;
    }
    fwrite($client, "HTTP/1.1 200 OK\r\nX-Stub: ");
    for ($byte = 0; $byte < 5; ++$byte) {
        sleep(2);
        if (@fwrite($client, 'a') !== 1) {
            exit;
        }
    }
    @fwrite($client, "\r\nContent-Length: 2\r\n\r\n{}");
    exit;
}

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
