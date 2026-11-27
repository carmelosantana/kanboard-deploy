<?php

namespace Kanboard\Plugin\Deploy\Backend\Http;

use JsonException;
use Kanboard\Plugin\Deploy\Backend\BackendException;

final class StreamTransport implements Transport
{
    private const ERROR_BODY_CAP = 8192;
    private const SUCCESS_BODY_CAP = 4 * 1024 * 1024;

    public function __construct(
        private readonly bool $allowHttp = false,
        private readonly float $timeout = 8,
    ) {
    }

    public function get(string $url, array $query, #[\SensitiveParameter] string $key): mixed
    {
        return $this->request('GET', $url, $query, $key);
    }

    public function post(string $url, array $body, #[\SensitiveParameter] string $key): mixed
    {
        return $this->request('POST', $url, $body, $key);
    }

    private function request(string $method, string $url, array $data, #[\SensitiveParameter] string $key): mixed
    {
        if ($key === '' || preg_match('/[\x00-\x1f\x7f]/', $key)) {
            throw new BackendException('unauthorized');
        }

        $headers = ['Accept: application/json', 'Connection: close', 'x-api-key: '.$key];
        $options = [
            'method' => $method,
            'follow_location' => 0,
            'max_redirects' => 0,
            'ignore_errors' => true,
            'timeout' => $this->timeout,
            'protocol_version' => 1.1,
        ];

        $wrapperTimedOut = false;
        // The wrapper can include request data in its warnings. Keep only the timeout signal.
        set_error_handler(static function (int $severity, string $message) use (&$wrapperTimedOut): bool {
            $wrapperTimedOut = $wrapperTimedOut || str_contains($message, 'timed out');
            return true;
        }, E_WARNING);

        try {
            $url = $this->validatedUrl($url, $headers);
            if ($method === 'POST') {
                $headers[] = 'Content-Type: application/json';
                try {
                    $options['content'] = json_encode($data, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new BackendException('bad_response');
                }
            } elseif ($data !== []) {
                $query = http_build_query($data, '', '&', PHP_QUERY_RFC3986);
                $url .= (str_contains($url, '?') ? '&' : '?').$query;
            }

            $options['header'] = $headers;
            $context = stream_context_create(['http' => $options]);
            $started = hrtime(true);
            $stream = fopen($url, 'rb', false, $context);
            if ($stream === false) {
                // The wrapper can report timeouts while reading headers as a generic open failure.
                $timedOut = $wrapperTimedOut || (hrtime(true) - $started) / 1e9 >= $this->timeout;
                throw new BackendException($timedOut ? 'timeout' : 'unreachable');
            }

            try {
                $metadata = stream_get_meta_data($stream);
                $status = $this->status($metadata['wrapper_data'] ?? []);
                $errorKeys = [];
                $readLimit = self::SUCCESS_BODY_CAP + 1;
                if ($status < 200 || $status >= 300) {
                    $errorKeys = $this->errorKeyVariants($key);
                    // Read enough to redact any encoded key that crosses the detail cap.
                    $readLimit = self::ERROR_BODY_CAP + max(array_map('strlen', $errorKeys));
                }
                $body = stream_get_contents($stream, $readLimit);
                if ($wrapperTimedOut || stream_get_meta_data($stream)['timed_out']) {
                    throw new BackendException('timeout', $status);
                }
                if ($body === false) {
                    throw new BackendException('unreachable', $status);
                }
            } finally {
                fclose($stream);
            }
        } finally {
            restore_error_handler();
        }

        return $this->decode(new Response($status, $body), $method, $key, $errorKeys);
    }

    private function validatedUrl(string $url, array &$headers): string
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')) {
            throw new BackendException('insecure_url');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme']);
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BackendException('insecure_url');
        }

        $url = explode('#', $url, 2)[0];
        if ($scheme === 'https') {
            return $url;
        }
        if ($scheme !== 'http' || !$this->allowHttp) {
            throw new BackendException('insecure_url');
        }

        $host = $parts['host'];
        $literal = str_starts_with($host, '[') ? substr($host, 1, -1) : $host;
        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            if (!self::isPrivate($literal)) {
                throw new BackendException('insecure_url');
            }
            return $url;
        }

        $addresses = gethostbynamel($host);
        if (!$addresses) {
            throw new BackendException('insecure_url');
        }
        foreach ($addresses as $address) {
            if (!self::isPrivate($address)) {
                throw new BackendException('insecure_url');
            }
        }

        // Use a checked address for the request so the wrapper cannot resolve the hostname again.
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $headers[] = 'Host: '.$host.$port;
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        return 'http://'.$addresses[0].$port.($parts['path'] ?? '/').$query;
    }

    private static function isPrivate(string $address): bool
    {
        $bytes = inet_pton($address);
        if (strlen($bytes) === 4) {
            $first = ord($bytes[0]);
            $second = ord($bytes[1]);

            return $first === 127 || $first === 10
                || ($first === 172 && $second >= 16 && $second <= 31)
                || ($first === 192 && $second === 168);
        }

        return $bytes === str_repeat("\x00", 15)."\x01"
            || (ord($bytes[0]) & 0xfe) === 0xfc;
    }

    private function status(#[\SensitiveParameter] array $headers): int
    {
        $status = 0;
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+ ([0-9]{3})(?: |$)/', $header, $match)) {
                $status = (int) $match[1];
            }
        }
        if ($status === 0) {
            throw new BackendException('bad_response');
        }
        return $status;
    }

    private function decode(
        #[\SensitiveParameter] Response $response,
        string $method,
        #[\SensitiveParameter] string $key,
        #[\SensitiveParameter] array $errorKeys,
    ): mixed
    {
        if (!$response->isSuccessful()) {
            $reason = match (true) {
                $response->status === 401, $response->status === 403 => 'unauthorized',
                $response->status === 429 => 'rate_limited',
                $response->status >= 300 && $response->status < 400 => 'redirect_refused',
                default => 'http_error',
            };
            throw new BackendException($reason, $response->status, $this->errorDetail($response->body, $errorKeys));
        }
        if (strlen($response->body) > self::SUCCESS_BODY_CAP || str_contains($response->body, $key)) {
            throw new BackendException('bad_response', $response->status);
        }
        if ($method === 'POST' && trim($response->body, " \t\r\n") === '') {
            return null;
        }

        try {
            $value = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BackendException('bad_response', $response->status);
        }
        if ($this->containsKey($value, $key)) {
            throw new BackendException('bad_response', $response->status);
        }

        return $value;
    }

    private function errorKeyVariants(#[\SensitiveParameter] string $key): array
    {
        $variants = [$key, rawurlencode($key), urlencode($key)];
        $json = json_encode($key);
        if ($json !== false) {
            $variants[] = substr($json, 1, -1);
        }
        return $variants;
    }

    private function errorDetail(
        #[\SensitiveParameter] string $body,
        #[\SensitiveParameter] array $errorKeys,
    ): string {
        // Strip ANSI control strings, CSI sequences and any remaining escape bytes.
        $body = preg_replace(
            '#\x1b(?:[\]PX^_].*?(?:\x07|\x1b\x5c|$)|\[[0-?]*[ -/]*[@-~]|[ -/]+[@-~]|[\x40-\x5a\x5c-\x5f])#s',
            '',
            $body,
        ) ?? '';
        $detail = strtr(str_replace("\x1b", '', $body), array_fill_keys($errorKeys, '[redacted]'));
        foreach ($errorKeys as $variant) {
            if (str_contains($detail, $variant)) {
                return '';
            }
        }

        return substr($detail, 0, self::ERROR_BODY_CAP);
    }

    private function containsKey(#[\SensitiveParameter] mixed $value, #[\SensitiveParameter] string $key): bool
    {
        if (is_array($value)) {
            foreach ($value as $field => $item) {
                if (str_contains((string) $field, $key) || $this->containsKey($item, $key)) {
                    return true;
                }
            }
            return false;
        }
        return is_scalar($value) && str_contains((string) $value, $key);
    }
}
