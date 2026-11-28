<?php

namespace Kanboard\Plugin\Deploy\Backend\Http;

use Closure;
use JsonException;
use Kanboard\Plugin\Deploy\Backend\BackendException;

final class StreamTransport implements Transport
{
    private const ERROR_BODY_CAP = 8192;
    private const SUCCESS_BODY_CAP = 4 * 1024 * 1024;

    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /** @var Closure(string, resource): (resource|false) */
    private readonly Closure $opener;

    public function __construct(
        private readonly bool $allowPrivate = false,
        private readonly float $timeout = 8,
        ?callable $resolver = null,
        ?callable $opener = null,
    ) {
        $this->resolver = ($resolver ?? self::defaultResolver(
            static fn (string $host): array => gethostbynamel($host) ?: [],
            static fn (string $host): array => array_column(dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ))(...);
        $this->opener = ($opener ?? static fn (string $url, $context) => fopen($url, 'r', false, $context))(...);
    }

    /**
     * @param callable(string): list<string> $a
     * @param callable(string): list<string> $aaaa
     * @return Closure(string): list<string>
     */
    public static function defaultResolver(callable $a, callable $aaaa): Closure
    {
        return static fn (string $host): array => array_merge($a($host), $aaaa($host));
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
            'protocol_version' => 1.1,
        ];

        $wrapperTimedOut = false;
        // The wrapper can include request data in its warnings. Keep only the timeout signal.
        set_error_handler(static function (int $severity, string $message) use (&$wrapperTimedOut): bool {
            $wrapperTimedOut = $wrapperTimedOut || str_contains($message, 'timed out');
            return true;
        }, E_WARNING);

        $deadline = microtime(true) + $this->timeout;
        try {
            [$url, $hostHeader, $tlsPeer] = $this->validatedUrl($url);
            $headers[] = 'Host: '.$hostHeader;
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

            $openBudget = $deadline - microtime(true);
            if ($openBudget <= 0) {
                throw new BackendException('timeout');
            }
            // Leave room for the wrapper to truncate its timeout to whole milliseconds.
            $options['timeout'] = $openBudget + 0.001;
            $options['header'] = $headers;
            $contextOptions = ['http' => $options];
            if ($tlsPeer !== null) {
                $contextOptions['ssl'] = [
                    'peer_name' => $tlsPeer,
                    'SNI_enabled' => true,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ];
            }
            $context = stream_context_create($contextOptions);
            $wrapperTimedOut = false;
            $stream = ($this->opener)($url, $context);
            if ($stream === false) {
                // The wrapper can report timeouts while reading headers as a generic open failure.
                $timedOut = $wrapperTimedOut || microtime(true) >= $deadline;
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
                $body = '';
                do {
                    $remaining = (int) ceil(($deadline - microtime(true)) * 1_000_000);
                    if ($remaining <= 0) {
                        throw new BackendException('timeout', $status);
                    }
                    stream_set_timeout($stream, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
                    $chunk = fread($stream, min(8192, $readLimit - strlen($body)));
                    if ($wrapperTimedOut || stream_get_meta_data($stream)['timed_out'] || microtime(true) >= $deadline) {
                        throw new BackendException('timeout', $status);
                    }
                    if ($chunk === false) {
                        throw new BackendException('unreachable', $status);
                    }
                    $body .= $chunk;
                } while (strlen($body) < $readLimit && !feof($stream));
            } finally {
                fclose($stream);
            }
        } finally {
            restore_error_handler();
        }

        return $this->decode(new Response($status, $body), $method, $key, $errorKeys);
    }

    /** @return array{string, string, ?string} Pinned URL, Host header value and TLS peer name. */
    private function validatedUrl(string $url): array
    {
        // An unbracketed IPv6 authority is a literal with no port.
        if (preg_match('~^(https?://)([^/?#]+)~i', $url, $match)
            && filter_var($match[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $url = $match[1].'['.$match[2].']'.substr($url, strlen($match[0]));
        }
        if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')) {
            throw new BackendException('insecure_url');
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme']);
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new BackendException('insecure_url');
        }

        if ($scheme !== 'https' && !($scheme === 'http' && $this->allowPrivate)) {
            throw new BackendException('insecure_url');
        }

        $host = rtrim($parts['host'], '.');
        $literal = str_starts_with($host, '[') ? substr($host, 1, -1) : $host;
        $addresses = filter_var($literal, FILTER_VALIDATE_IP) ? [$literal] : ($this->resolver)($host);
        if (!$addresses) {
            throw new BackendException('insecure_url');
        }
        foreach ($addresses as $address) {
            $kind = self::classifyAddress($address);
            if ($kind === 'blocked'
                || ($kind === 'private' && !$this->allowPrivate)
                || ($scheme === 'http' && $kind !== 'private')) {
                throw new BackendException('insecure_url');
            }
        }

        // Use a checked address to open the stream and the original host for HTTP and TLS.
        $address = $addresses[0];
        $pinnedHost = str_contains($address, ':') ? '['.$address.']' : $address;
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $pinnedUrl = $scheme.'://'.$pinnedHost.$port.($parts['path'] ?? '/').$query;
        return [$pinnedUrl, $host.$port, $scheme === 'https' ? $literal : null];
    }

    private static function classifyAddress(string $address): string
    {
        $bytes = inet_pton($address);
        if ($bytes === false) {
            return 'blocked';
        }

        if (strlen($bytes) === 16) {
            if ($bytes === str_repeat("\x00", 16)) {
                return 'blocked';
            }
            if ($bytes === str_repeat("\x00", 15)."\x01") {
                return 'private';
            }

            $bytes = self::embeddedIpv4($bytes) ?? $bytes;
        }

        $first = ord($bytes[0]);
        $second = ord($bytes[1]);
        if (strlen($bytes) === 4) {
            return match (true) {
                $first === 0, $first >= 224,
                $first === 169 && $second === 254,
                substr($bytes, 0, 3) === "\xc0\x00\x00" => 'blocked',
                $first === 127, $first === 10,
                $first === 100 && ($second & 0xc0) === 64,
                $first === 172 && ($second & 0xf0) === 16,
                $first === 192 && $second === 168 => 'private',
                default => 'public',
            };
        }

        return match (true) {
            $first === 0xff,
            $first === 0xfe && $second >= 0x80 => 'blocked',
            ($first & 0xfe) === 0xfc => 'private',
            default => 'public',
        };
    }

    private static function embeddedIpv4(string $bytes): ?string
    {
        return match (true) {
            // IPv4-compatible, IPv4-mapped, IPv4-translated and well-known NAT64.
            str_starts_with($bytes, str_repeat("\x00", 12)),
            str_starts_with($bytes, str_repeat("\x00", 10)."\xff\xff"),
            str_starts_with($bytes, str_repeat("\x00", 8)."\xff\xff\x00\x00"),
            str_starts_with($bytes, "\x00\x64\xff\x9b".str_repeat("\x00", 8)) => substr($bytes, 12),
            // Local-use NAT64 splits IPv4 around the reserved octet at offset 8.
            str_starts_with($bytes, "\x00\x64\xff\x9b\x00\x01") => substr($bytes, 6, 2).substr($bytes, 9, 2),
            // 6to4 carries the IPv4 address after the prefix. Teredo inverts its client address.
            str_starts_with($bytes, "\x20\x02") => substr($bytes, 2, 4),
            str_starts_with($bytes, "\x20\x01\x00\x00") => ~substr($bytes, 12),
            default => null,
        };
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
