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
        $transport = new StreamTransport(true);
        $exception = $this->failure(fn () => $transport->get('http://example.com', [], self::KEY));
        $this->assertSame('insecure_url', $exception->reason());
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
