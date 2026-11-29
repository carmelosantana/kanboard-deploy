<?php

namespace Kanboard\Plugin\Deploy\Backend\Http;

use Closure;
use JsonException;
use Kanboard\Plugin\Deploy\Backend\BackendException;

final class StreamTransport implements Transport
{
    private const HEADER_CAP = 64 * 1024;
    private const ERROR_BODY_CAP = 8192;
    private const SUCCESS_BODY_CAP = 4 * 1024 * 1024;

    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;

    /** @var null|Closure(string, resource, float, list<string>): (resource|false) Opens a TCP stream for a pinned URL. */
    private readonly ?Closure $opener;

    public function __construct(
        private readonly bool $allowPrivate = false,
        private readonly float $timeout = 8,
        ?callable $resolver = null,
        ?callable $opener = null,
        private readonly ?string $caFile = null,
    ) {
        $this->resolver = ($resolver ?? self::defaultResolver(
            static fn (string $host): array => gethostbynamel($host) ?: [],
            static fn (string $host): array => array_column(dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ))(...);
        $this->opener = $opener === null ? null : $opener(...);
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
        $content = '';
        set_error_handler(static fn (): bool => true, E_WARNING);

        $deadline = hrtime(true) / 1e9 + $this->timeout;
        try {
            [$url, $hostHeader, $tlsPeer] = $this->validatedUrl($url);
            $headers[] = 'Host: '.$hostHeader;
            if ($method === 'POST') {
                $headers[] = 'Content-Type: application/json';
                try {
                    $content = json_encode($data, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new BackendException('bad_response');
                }
                $headers[] = 'Content-Length: '.strlen($content);
            } elseif ($data !== []) {
                $query = http_build_query($data, '', '&', PHP_QUERY_RFC3986);
                $url .= (str_contains($url, '?') ? '&' : '?').$query;
            }

            $contextOptions = [];
            if ($tlsPeer !== null) {
                $contextOptions['ssl'] = [
                    'peer_name' => $tlsPeer,
                    'SNI_enabled' => true,
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ];
                if ($this->caFile !== null) {
                    $contextOptions['ssl']['cafile'] = $this->caFile;
                }
            }
            $context = stream_context_create($contextOptions);
            $stream = $this->connect($url, $context, $deadline, $headers);
            if ($stream === false) {
                $this->remaining($deadline);
                throw new BackendException('unreachable');
            }

            try {
                $buffer = '';
                $parts = parse_url($url);
                $target = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
                $this->send($stream, "$method $target HTTP/1.1\r\n".implode("\r\n", $headers)."\r\n\r\n".$content, $deadline);
                [$status, $responseHeaders] = $this->readHeaders($stream, $buffer, $deadline);

                $errorKeys = [];
                $readLimit = self::SUCCESS_BODY_CAP + 1;
                if ($status < 200 || $status >= 300) {
                    $errorKeys = $this->errorKeyVariants($key);
                    // Read enough to redact any encoded key that crosses the detail cap.
                    $readLimit = self::ERROR_BODY_CAP + max(array_map('strlen', $errorKeys));
                }
                $body = $this->readBody($stream, $buffer, $responseHeaders, $readLimit, $deadline, $status);
            } finally {
                fclose($stream);
            }
        } finally {
            restore_error_handler();
        }

        return $this->decode(new Response($status, $body), $method, $key, $errorKeys);
    }

    private function connect(string $url, $context, float $deadline, #[\SensitiveParameter] array $headers)
    {
        $parts = parse_url($url);
        $tls = $parts['scheme'] === 'https';
        $port = $parts['port'] ?? ($tls ? 443 : 80);
        $timeout = $this->remaining($deadline) / 1e6;
        $stream = $this->opener === null
            ? stream_socket_client('tcp://'.$parts['host'].':'.$port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context)
            : ($this->opener)($url, $context, $timeout, $headers);
        if ($stream === false || !$tls) {
            return $stream;
        }

        try {
            if ($this->enableTls($stream, $deadline)) {
                return $stream;
            }
        } catch (BackendException $exception) {
            fclose($stream);
            throw $exception;
        }
        fclose($stream);
        return false;
    }

    private function enableTls($stream, float $deadline): bool
    {
        if (!stream_set_blocking($stream, false)) {
            return false;
        }

        while (true) {
            $this->remaining($deadline);
            $encrypted = stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $remaining = $this->remaining($deadline);
            if ($encrypted !== 0) {
                return $encrypted && stream_set_blocking($stream, true);
            }

            $read = $write = [$stream];
            $except = null;
            $ready = stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
            if ($ready === false) {
                return false;
            }
            if ($ready === 0) {
                throw new BackendException('timeout');
            }
            if ($read === []) {
                // A writable socket can still be waiting for a TLS reply.
                usleep(min(1_000, $this->remaining($deadline)));
            }
        }
    }

    private function remaining(float $deadline, ?int $status = null): int
    {
        $remaining = (int) ceil(($deadline - hrtime(true) / 1e9) * 1e6);
        if ($remaining <= 0) {
            throw new BackendException('timeout', $status);
        }
        return $remaining;
    }

    private function setTimeout($stream, float $deadline, ?int $status = null): void
    {
        $remaining = $this->remaining($deadline, $status);
        stream_set_timeout($stream, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
    }

    private function checkTimeout($stream, float $deadline, ?int $status = null): void
    {
        if (hrtime(true) / 1e9 >= $deadline || stream_get_meta_data($stream)['timed_out']) {
            throw new BackendException('timeout', $status);
        }
    }

    private function send($stream, #[\SensitiveParameter] string $request, float $deadline): void
    {
        while ($request !== '') {
            $this->setTimeout($stream, $deadline);
            $written = fwrite($stream, $request);
            $this->checkTimeout($stream, $deadline);
            if (!$written) {
                throw new BackendException('unreachable');
            }
            $request = substr($request, $written);
        }
    }

    private function read($stream, int $length, float $deadline, ?int $status): string
    {
        $this->setTimeout($stream, $deadline, $status);
        $chunk = fread($stream, $length);
        $this->checkTimeout($stream, $deadline, $status);
        if ($chunk === false) {
            throw new BackendException('unreachable', $status);
        }
        return $chunk;
    }

    private function readLine($stream, #[\SensitiveParameter] string &$buffer, int $limit, float $deadline, ?int $status): string
    {
        while (($newline = strpos($buffer, "\n")) === false && strlen($buffer) < $limit) {
            $chunk = $this->read($stream, min(8192, $limit - strlen($buffer)), $deadline, $status);
            if ($chunk === '') {
                break;
            }
            $buffer .= $chunk;
        }
        if ($newline === false || $newline >= $limit) {
            throw new BackendException('bad_response', $status);
        }
        $line = substr($buffer, 0, $newline + 1);
        $buffer = substr($buffer, $newline + 1);
        return $line;
    }

    private function readHeaders($stream, #[\SensitiveParameter] string &$buffer, float $deadline): array
    {
        $remaining = self::HEADER_CAP;
        do {
            $line = $this->readLine($stream, $buffer, $remaining, $deadline, null);
            $remaining -= strlen($line);
            $status = $this->status([rtrim($line, "\r\n")]);
            $headers = [];
            do {
                $line = $this->readLine($stream, $buffer, $remaining, $deadline, $status);
                $remaining -= strlen($line);
                $line = rtrim($line, "\r\n");
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower($name);
                    $headers[$name] = isset($headers[$name]) ? $headers[$name].','.trim($value) : trim($value);
                }
            } while ($line !== '');
        } while ($status >= 100 && $status < 200 && $status !== 101);

        return [$status, $headers];
    }

    private function readBody(
        $stream,
        #[\SensitiveParameter] string &$buffer,
        #[\SensitiveParameter] array $headers,
        int $limit,
        float $deadline,
        int $status,
    ): string {
        if ($status === 204 || $status === 304 || ($status >= 100 && $status < 200)) {
            return '';
        }
        $encoding = $headers['transfer-encoding'] ?? '';
        if (preg_match('/(?:^|,)\s*chunked$/iD', $encoding)) {
            return $this->readChunked($stream, $buffer, $limit, $deadline, $status);
        }
        $length = $encoding === '' ? ($headers['content-length'] ?? null) : null;
        if ($length !== null && preg_match('/^[0-9]+$/D', $length) !== 1) {
            throw new BackendException('bad_response', $status);
        }
        $length = $length === null ? null : min((int) $length, $limit);
        $body = $this->readBytes($stream, $buffer, $length ?? $limit, $deadline, $status);
        if ($length !== null && strlen($body) !== $length) {
            throw new BackendException('bad_response', $status);
        }
        return $body;
    }

    private function readChunked($stream, #[\SensitiveParameter] string &$buffer, int $limit, float $deadline, int $status): string
    {
        $body = '';
        while (strlen($body) < $limit) {
            $line = $this->readLine($stream, $buffer, 8192, $deadline, $status);
            if (!preg_match('/^([0-9a-f]+)(?:;[^\r\n]*)?\r\n$/iD', $line, $match)) {
                throw new BackendException('bad_response', $status);
            }
            $size = hexdec($match[1]);
            if ($size === 0) {
                break;
            }
            $length = min($size, $limit - strlen($body));
            $chunk = $this->readBytes($stream, $buffer, $length, $deadline, $status);
            if (strlen($chunk) !== $length
                || ($length === $size && $this->readBytes($stream, $buffer, 2, $deadline, $status) !== "\r\n")) {
                throw new BackendException('bad_response', $status);
            }
            $body .= $chunk;
        }
        return $body;
    }

    private function readBytes($stream, #[\SensitiveParameter] string &$buffer, int $length, float $deadline, int $status): string
    {
        $value = substr($buffer, 0, $length);
        $buffer = substr($buffer, strlen($value));
        while (strlen($value) < $length && !feof($stream)) {
            $chunk = $this->read($stream, min(8192, $length - strlen($value)), $deadline, $status);
            if ($chunk === '') {
                break;
            }
            $value .= $chunk;
        }
        return $value;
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
            $kind = self::classifyAddress($address, $scheme === 'https');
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

    private static function classifyAddress(string $address, bool $allowTunnels): string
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

            $bytes = self::embeddedIpv4($bytes, $allowTunnels) ?? $bytes;
        }

        // Deny cloud metadata endpoints even when private destinations are enabled.
        if ($bytes === inet_pton('100.100.100.200') || $bytes === inet_pton('fd00:ec2::254')) {
            return 'blocked';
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

    private static function embeddedIpv4(string $bytes, bool $allowTunnels): ?string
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
            $allowTunnels && str_starts_with($bytes, "\x20\x02") => substr($bytes, 2, 4),
            $allowTunnels && str_starts_with($bytes, "\x20\x01\x00\x00") => ~substr($bytes, 12),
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
