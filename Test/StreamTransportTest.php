<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Backend\Http\StreamTransport;
use Kanboard\Plugin\Deploy\Test\Http\StubServer;
use KanboardTests\units\Base;

final class StreamTransportTest extends Base
{
    private const KEY = 'test-key-0123456789abcdef';

    private ?StubServer $stub = null;

    protected function tearDown(): void
    {
        try {
            $this->stub?->stop();
        } finally {
            parent::tearDown();
        }
    }

    public function testGetDecodesJsonAndSendsKeyHeader(): void
    {
        // Killed by dropping the key header or dropping either query.
        $url = $this->startStub()->url('/ok-json?existing=1');
        $result = (new StreamTransport(true))->get($url, ['app' => 'web & api'], self::KEY);
        $this->assertSame(['ok' => true, 'query' => ['existing' => '1', 'app' => 'web & api']], $result);
        $this->assertTrue($this->stub->sawKey(self::KEY), 'The stub did not receive the expected key header');
    }

    public function testPostAcceptsAnEmptyBody(): void
    {
        // Killed by requiring JSON on an empty POST response.
        $url = $this->startStub()->url('/empty');
        $this->assertNull((new StreamTransport(true))->post($url, [], self::KEY));
    }

    public function testPostSendsJsonAndDecodesTheResponse(): void
    {
        // Killed by omitting or form-encoding the request body.
        $url = $this->startStub()->url('/post-json');
        $body = ['name' => 'web', 'enabled' => true];
        $this->assertSame($body, (new StreamTransport(true))->post($url, $body, self::KEY));
    }

    public function testGetRejectsHtml(): void
    {
        // Killed by tolerating non-JSON GET responses.
        $this->assertSame('bad_response', $this->getFailure('/html')->reason());
    }

    public function testRedirectIsRefusedWithoutVisitingItsDestination(): void
    {
        // Killed by following redirects.
        $this->assertSame('redirect_refused', $this->getFailure('/redirect')->reason());
        $this->assertFalse($this->stub->sawRedirect());
    }

    /** @dataProvider authenticationAndRateLimitStatuses */
    public function testMapsHttpStatus(int $status, string $reason): void
    {
        // Killed by mapping these statuses to http_error.
        $exception = $this->getFailure('/'.$status);
        $this->assertSame($reason, $exception->reason());
        $this->assertSame($status, $exception->status());
    }

    public static function authenticationAndRateLimitStatuses(): array
    {
        return [[401, 'unauthorized'], [403, 'unauthorized'], [429, 'rate_limited']];
    }

    public function testErrorDetailIsCappedStrippedAndRedacted(): void
    {
        // Killed by removing the cap, ANSI stripping, key redaction, or the get() key's SensitiveParameter attribute.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $maxLength = ini_set('zend.exception_string_param_max_len', '64');
        try {
            $exception = $this->getFailure('/500-big');
            $trace = (string) $exception;
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
            ini_set('zend.exception_string_param_max_len', $maxLength);
        }
        $detail = $exception->detail();

        $this->assertSame('http_error', $exception->reason());
        $this->assertSame(500, $exception->status());
        $this->assertSame('Dokploy http_error', $exception->getMessage());
        $this->assertLessThanOrEqual(8192, strlen($detail));
        $this->assertTrue(str_contains($detail, '[redacted]'), 'The detail is missing the redaction marker');
        $this->assertFalse(str_contains($detail, "\x1b"), 'The detail contains an escape byte');
        foreach ([$exception->getMessage(), $detail, $trace] as $diagnostic) {
            $this->assertFalse(str_contains($diagnostic, self::KEY), 'A diagnostic contains the API key');
        }
    }

    /** @dataProvider errorKeyEncodings */
    public function testErrorDetailRedactsKeysAcrossTheCap(string $path, callable $encodeKey): void
    {
        // Killed by capping before redaction, insufficient lookahead, or omitting any key encoding.
        $key = 'test"/ key+% &-0123456789abcdef';
        $url = $this->startStub()->url($path);
        $exception = $this->failure(fn () => (new StreamTransport(true))->get($url, [], $key));
        $detail = $exception->detail();

        $this->assertSame('http_error', $exception->reason());
        $this->assertLessThanOrEqual(8192, strlen($detail));
        // Every longer prefix also contains these first eight bytes.
        $this->assertFalse(str_contains($detail, substr($encodeKey($key), 0, 8)), 'The detail contains a key prefix');
        $this->assertTrue(str_contains($detail, '[redacted]'), 'The detail is missing the redaction marker');
    }

    public static function errorKeyEncodings(): array
    {
        return [
            'raw' => ['/500-boundary', static fn (string $key): string => $key],
            'JSON' => ['/500-json-key', static fn (string $key): string => substr(json_encode($key, JSON_THROW_ON_ERROR), 1, -1)],
            'raw URL' => ['/500-rawurl-key', rawurlencode(...)],
            'form URL' => ['/500-form-key', urlencode(...)],
        ];
    }

    public function testSlowResponseTimesOutWithinThreeSeconds(): void
    {
        // Killed by omitting the configured timeout.
        $url = $this->startStub()->url('/slow');
        $transport = new StreamTransport(true, 1);
        $started = hrtime(true);
        $exception = $this->failure(fn () => $transport->get($url, [], self::KEY));
        $this->assertSame('timeout', $exception->reason());
        $this->assertLessThan(3, (hrtime(true) - $started) / 1e9);
    }

    public function testTricklingBodyTimesOutWithinFourSeconds(): void
    {
        $socket = StubServer::reservePort();
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        // Keep this route local to the test so the shared stub remains unchanged.
        $router = tempnam(sys_get_temp_dir(), 'deploy-trickle-');
        file_put_contents($router, <<<'PHP'
            <?php
            if ($_SERVER['REQUEST_URI'] !== '/trickle') {
                http_response_code(404);
                return;
            }
            header('Content-Type: application/json');
            header('Content-Length: 40');
            for ($byte = 0; $byte < 40; ++$byte) {
                echo ' ';
                flush();
                usleep(500_000);
            }
            PHP);
        $server = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        try {
            $this->assertTrue(is_resource($server), 'Could not launch the trickle stub');
            stream_set_timeout($pipes[2], 2);
            $this->assertStringContainsString('started', fgets($pipes[2]) ?: '', 'The trickle stub did not start');
            $transport = new StreamTransport(true, 2);
            $started = microtime(true);
            $exception = $this->failure(fn () => $transport->get('http://'.$address.'/trickle', [], self::KEY));
            $this->assertLessThan(4, microtime(true) - $started);
            $this->assertSame('timeout', $exception->reason());
            $this->assertSame(200, $exception->status());
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                fclose($pipes[2]);
                proc_close($server);
            }
            unlink($router);
        }
    }

    public function testTricklingHeadersTimeOutWithinTheTotalBudget(): void
    {
        [$server, $url] = $this->startRawStub('trickle-headers');
        try {
            $transport = new StreamTransport(true);
            $started = hrtime(true);
            $exception = $this->failure(fn () => $transport->get($url, [], self::KEY));
            $elapsed = (hrtime(true) - $started) / 1e9;
            $this->assertSame('timeout', $exception->reason());
            $this->assertGreaterThanOrEqual(7, $elapsed);
            $this->assertLessThanOrEqual(9, $elapsed);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testReadsChunkedJsonAfterAnInformationalResponse(): void
    {
        [$server, $url] = $this->startRawStub('chunked');
        try {
            $this->assertSame(['ok' => true], (new StreamTransport(true))->get($url, [], self::KEY));
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @dataProvider tlsConnectDelays */
    public function testSilentTlsPeerTimesOutWithinTheTotalBudget(float $connectDelay): void
    {
        [$server, $url] = $this->startRawStub('silent-tls');
        try {
            $opener = $connectDelay === 0.0 ? null : static function (string $url, $context, float $timeout) use ($connectDelay) {
                $stream = stream_socket_client('tcp://'.parse_url($url, PHP_URL_HOST).':'.parse_url($url, PHP_URL_PORT),
                    $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
                // Simulate a slow connect after the socket has captured its connect timeout.
                usleep((int) ($connectDelay * 1e6));
                return $stream;
            };
            $transport = new StreamTransport(true, 2, opener: $opener);
            $started = hrtime(true);
            $exception = $this->failure(fn () => $transport->get($url, [], self::KEY));
            $elapsed = (hrtime(true) - $started) / 1e9;
            $this->assertSame('timeout', $exception->reason());
            $this->assertGreaterThanOrEqual(1.9, $elapsed);
            $this->assertLessThan(3, $elapsed);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public static function tlsConnectDelays(): array
    {
        return ['ordinary TCP connect' => [0.0], 'slow TCP connect' => [1.5]];
    }

    /** @dataProvider tlsVerificationCases */
    public function testVerifiesTlsCertificateOnTheRealConnection(string $host, bool $trustCert, ?string $reason): void
    {
        $directory = sys_get_temp_dir().'/deploy-tls-'.bin2hex(random_bytes(8));
        $this->assertTrue(mkdir($directory, 0700));
        $certFile = $directory.'/cert.pem';
        $keyFile = $directory.'/key.pem';
        try {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'dokploy.test'], $key);
            $cert = openssl_csr_sign($csr, null, $key, 1);
            $this->assertTrue(openssl_x509_export_to_file($cert, $certFile));
            $this->assertTrue(openssl_pkey_export_to_file($key, $keyFile));

            [$server, $url] = $this->startRawStub('tls', $host, $certFile, $keyFile);
            try {
                $options = ['resolver' => static fn (string $name): array => ['127.0.0.1']];
                if ($trustCert) {
                    $options['caFile'] = $certFile;
                }
                $transport = new StreamTransport(true, 2, ...$options);
                $request = fn () => $transport->get($url, [], self::KEY);
                if ($reason === null) {
                    $this->assertSame(['ok' => true], $request());
                } else {
                    $this->assertSame($reason, $this->failure($request)->reason());
                }
            } finally {
                proc_terminate($server);
                proc_close($server);
            }
        } finally {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public static function tlsVerificationCases(): array
    {
        return [
            'untrusted certificate' => ['dokploy.test', false, 'unreachable'],
            'trusted certificate, matching name' => ['dokploy.test', true, null],
            'trusted certificate, wrong name' => ['wrong.test', true, 'unreachable'],
        ];
    }

    private function startRawStub(string $response, string $host = '127.0.0.1', string ...$args): array
    {
        $server = proc_open(
            [PHP_BINARY, __DIR__.'/Http/stub.php', $response, ...$args],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($server);
        stream_set_timeout($pipes[1], 2);
        $address = trim(fgets($pipes[1]) ?: '');
        fclose($pipes[1]);
        if (!preg_match('/^127\.0\.0\.1:([0-9]+)$/D', $address, $match)) {
            proc_terminate($server);
            proc_close($server);
            $this->fail('The raw stub did not start');
        }
        $scheme = str_ends_with($response, 'tls') ? 'https' : 'http';
        $url = $scheme.'://'.$host.':'.$match[1].'/'.$response;
        return [$server, $url];
    }

    public function testOversizedSuccessIsRejected(): void
    {
        // Killed by removing the success body cap.
        $this->assertSame('bad_response', $this->getFailure('/huge')->reason());
    }

    public function testSuccessWithAnEchoedKeyIsRejected(): void
    {
        // Killed by returning decoded JSON that contains the key.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            $exception = $this->getFailure('/echo-key');
            $this->assertSame('bad_response', $exception->reason());
            $trace = json_encode($exception->getTrace(), JSON_THROW_ON_ERROR);
            $this->assertFalse(str_contains($trace, substr(self::KEY, 1)), 'The exception trace contains the echoed key');
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArgs);
        }
    }

    public function testRefusedPortIsUnreachable(): void
    {
        // Killed by treating all open failures as timeouts.
        $socket = StubServer::reservePort();
        try {
            $url = 'http://127.0.0.1:'.StubServer::port($socket).'/ok-json';
            $exception = $this->failure(fn () => (new StreamTransport(true))->get($url, [], self::KEY));
            $this->assertSame('unreachable', $exception->reason());
        } finally {
            fclose($socket);
        }
    }

    public function testHttpRequiresExplicitOptIn(): void
    {
        // Killed by accepting HTTP regardless of the connection flag.
        $url = $this->startStub()->url('/ok-json');
        $transport = new StreamTransport();
        $publicFailure = $this->failure(fn () => $transport->get('http://example.com', [], self::KEY));
        $localFailure = $this->failure(fn () => $transport->get($url, [], self::KEY));
        $this->assertSame('insecure_url', $publicFailure->reason());
        $this->assertSame('insecure_url', $localFailure->reason());
        $this->assertFalse($this->stub->sawKey(self::KEY));
    }

    public function testHttpOptInAllowsLoopbackHostnames(): void
    {
        // Killed by checking only IP literals.
        $url = $this->startStub()->url('/ok-json', 'localhost');
        $this->assertSame(['ok' => true, 'query' => []], (new StreamTransport(true))->get($url, [], self::KEY));
    }

    public function testHttpOptInStillRejectsPublicHosts(): void
    {
        // Killed by skipping the host check.
        $transport = new StreamTransport(true, resolver: static fn (string $host): array => ['93.184.216.34']);
        $exception = $this->failure(fn () => $transport->get('http://example.com', [], self::KEY));
        $this->assertSame('insecure_url', $exception->reason());
    }

    /** @dataProvider rejectedAddresses */
    public function testRejectsDisallowedAddressesBeforeOpening(
        string $host,
        array $addresses,
        bool $allowPrivate,
        string $scheme = 'https',
    ): void {
        $opened = false;
        $transport = new StreamTransport(
            allowPrivate: $allowPrivate,
            resolver: static fn (string $name): array => $addresses,
            opener: static function () use (&$opened): false {
                $opened = true;
                return false;
            },
        );

        $exception = $this->failure(fn () => $transport->get($scheme.'://'.$host.'/api', [], self::KEY));
        $this->assertFalse($opened);
        $this->assertSame('insecure_url', $exception->reason());
    }

    public static function rejectedAddresses(): array
    {
        // Killed by skipping the HTTPS check, checking only the first answer, or accepting a blocked range.
        return [
            'shared IPv4 metadata with opt-in' => ['metadata.test', ['100.100.100.200'], true],
            'mapped IPv4 metadata with opt-in' => ['metadata.test', ['::ffff:100.100.100.200'], true],
            'NAT64 IPv4 metadata with opt-in' => ['metadata.test', ['64:ff9b::100.100.100.200'], true],
            'IPv6 metadata with opt-in' => ['metadata.test', ['fd00:ec2::254'], true],
            'metadata with opt-in' => ['metadata.test', ['169.254.169.254'], true],
            'private without opt-in' => ['lan.test', ['10.0.0.5'], false],
            'mixed public and private' => ['dokploy.example', ['93.184.216.34', '10.0.0.1'], false],
            'HTTP mixed private and public' => ['dokploy.example', ['10.0.0.1', '2606:4700::1'], true, 'http'],
            'HTTP 6to4 with private IPv4' => ['lan.test', ['2002:c0a8:0101::1'], true, 'http'],
            'HTTP Teredo with private IPv4' => ['lan.test', ['2001:0:4136:e378:8000:63bf:3f57:fefe'], true, 'http'],
            'mixed public and blocked IPv6' => ['dokploy.example', ['93.184.216.34', 'fe80::1'], true],
            'no DNS answers' => ['dokploy.example', [], true],
            'invalid DNS answer' => ['dokploy.example', ['93.184.216.34', 'invalid'], true],
            'IPv4 this network' => ['blocked.test', ['0.1.2.3'], true],
            'HTTPS shared address space without opt-in' => ['100.64.0.1', [], false],
            'HTTP shared address space without opt-in' => ['100.64.0.1', [], false, 'http'],
            'IPv4 protocol assignments' => ['blocked.test', ['192.0.0.8'], true],
            'IPv4 multicast' => ['blocked.test', ['224.0.0.1'], true],
            'IPv4 reserved' => ['blocked.test', ['240.0.0.1'], true],
            'IPv4 broadcast' => ['blocked.test', ['255.255.255.255'], true],
            'IPv6 unspecified' => ['blocked.test', ['::'], true],
            'IPv6 multicast' => ['blocked.test', ['ff02::1'], true],
            'IPv6 site local' => ['blocked.test', ['fec0::1'], true],
            'IPv6 mapped loopback' => ['blocked.test', ['::ffff:127.0.0.1'], false],
            'IPv6 compatible loopback' => ['blocked.test', ['::127.0.0.1'], false],
            'IPv6 translated loopback' => ['blocked.test', ['::ffff:0:7f00:1'], false],
            'IPv6 6to4 loopback' => ['blocked.test', ['2002:7f00:1::'], false],
            'IPv6 Teredo loopback' => ['blocked.test', ['2001:0:4136:e378:8000:63bf:80ff:fffe'], false],
            'IPv6 NAT64 metadata' => ['blocked.test', ['64:ff9b::a9fe:a9fe'], true],
            'IPv6 local-use NAT64 metadata' => ['blocked.test', ['64:ff9b:1:a9fe:a9:fe00::'], true],
        ];
    }

    /** @dataProvider pinnedAddresses */
    public function testHttpsPinsTheAddressAndVerifiesTheOriginalHost(
        string $urlHost,
        array $addresses,
        bool $allowPrivate,
        string $pinnedHost,
        string $peerName,
        array $expectedLookups,
        ?string $hostHeader = null,
    ): void {
        // Killed by passing a hostname to the opener, resolving twice, or checking TLS against the pinned IP.
        $lookups = [];
        $openedUrl = null;
        $options = [];
        $headers = [];
        $transport = new StreamTransport(
            allowPrivate: $allowPrivate,
            resolver: static function (string $host) use ($addresses, &$lookups): array {
                $lookups[] = $host;
                return $addresses;
            },
            opener: static function (string $url, $context, float $timeout, array $requestHeaders) use (&$openedUrl, &$options, &$headers): false {
                $openedUrl = $url;
                $options = stream_context_get_options($context);
                $headers = $requestHeaders;
                return false;
            },
        );
        $url = 'https://'.$urlHost.'/dokploy/api?keep=1#fragment';
        $exception = $this->failure(fn () => $transport->get($url, ['a' => 'b c'], self::KEY));

        $this->assertSame('unreachable', $exception->reason());
        $this->assertSame($expectedLookups, $lookups);
        $this->assertSame('https://'.$pinnedHost.'/dokploy/api?keep=1&a=b%20c', $openedUrl);
        $this->assertContains('Host: '.($hostHeader ?? $urlHost), $headers);
        $this->assertSame($peerName, $options['ssl']['peer_name']);
        $this->assertTrue($options['ssl']['SNI_enabled']);
        $this->assertTrue($options['ssl']['verify_peer']);
        $this->assertTrue($options['ssl']['verify_peer_name']);
        $this->assertArrayNotHasKey('http', $options);
    }

    public static function pinnedAddresses(): array
    {
        return [
            'private with opt-in' => ['lan.test', ['10.0.0.5'], true, '10.0.0.5', 'lan.test', ['lan.test']],
            '6to4 with private IPv4 and opt-in' => ['lan.test', ['2002:c0a8:0101::1'], true, '[2002:c0a8:0101::1]', 'lan.test', ['lan.test']],
            'Teredo with private IPv4 and opt-in' => ['lan.test', ['2001:0:4136:e378:8000:63bf:3f57:fefe'], true, '[2001:0:4136:e378:8000:63bf:3f57:fefe]', 'lan.test', ['lan.test']],
            'unique local IPv6 with opt-in' => ['lan.test', ['fd12::1'], true, '[fd12::1]', 'lan.test', ['lan.test']],
            'shared address space with opt-in' => ['100.64.0.1', [], true, '100.64.0.1', '100.64.0.1', []],
            'trailing DNS dot' => ['dokploy.example.', ['93.184.216.34'], false, '93.184.216.34', 'dokploy.example', ['dokploy.example'], 'dokploy.example'],
            'public with port' => ['dokploy.example:8443', ['93.184.216.34', '93.184.216.35'], false, '93.184.216.34:8443', 'dokploy.example', ['dokploy.example']],
            'public IPv6' => ['dokploy.example', ['2606:4700::1'], false, '[2606:4700::1]', 'dokploy.example', ['dokploy.example']],
            'literal IPv4' => ['93.184.216.34', [], false, '93.184.216.34', '93.184.216.34', []],
            'literal IPv6' => ['[::1]', [], true, '[::1]', '::1', []],
            'unbracketed IPv6' => ['::1', [], true, '[::1]', '::1', [], '[::1]'],
        ];
    }

    /** @dataProvider pinnedHttpAddresses */
    public function testHttpPinsTheAddressAndPreservesTheHost(string $host, array $addresses, string $pinnedHost): void
    {
        $openedUrl = null;
        $headers = [];
        $transport = new StreamTransport(
            allowPrivate: true,
            resolver: static fn (string $name): array => $addresses,
            opener: static function (string $url, $context, float $timeout, array $requestHeaders) use (&$openedUrl, &$headers): false {
                $openedUrl = $url;
                $headers = $requestHeaders;
                return false;
            },
        );
        $exception = $this->failure(fn () => $transport->get('http://'.$host.':8080/x', [], self::KEY));
        $this->assertSame('unreachable', $exception->reason());
        $this->assertSame('http://'.$pinnedHost.':8080/x', $openedUrl);
        $this->assertContains('Host: '.$host.':8080', $headers);
    }

    public static function pinnedHttpAddresses(): array
    {
        return [
            'private hostname' => ['lan.test', ['10.0.0.5'], '10.0.0.5'],
            'shared address space' => ['100.64.0.1', [], '100.64.0.1'],
        ];
    }

    public function testDefaultResolverMergesBothAddressFamiliesWithIPv4First(): void
    {
        $aaaa = static fn (string $host): array => ['2606:4700::1'];
        $ipv6Only = StreamTransport::defaultResolver(static fn (string $host): array => [], $aaaa);
        $dualStack = StreamTransport::defaultResolver(static fn (string $host): array => ['93.184.216.34'], $aaaa);

        $this->assertSame(['2606:4700::1'], $ipv6Only('dokploy.example'));
        $this->assertSame(['93.184.216.34', '2606:4700::1'], $dualStack('dokploy.example'));
    }

    private function startStub(): StubServer
    {
        return $this->stub = new StubServer();
    }

    private function getFailure(string $path): BackendException
    {
        $url = $this->startStub()->url($path);
        return $this->failure(fn () => (new StreamTransport(true))->get($url, [], self::KEY));
    }

    private function failure(callable $request): BackendException
    {
        try {
            $request();
        } catch (BackendException $exception) {
            return $exception;
        }
        $this->fail('Expected a BackendException');
    }
}
