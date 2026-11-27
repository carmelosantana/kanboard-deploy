<?php

namespace Kanboard\Plugin\Deploy\Test\Http;

use RuntimeException;

final class StubServer
{
    private const HOST = '127.0.0.1';

    private string $directory;
    private int $port;
    private $process;

    public function __construct()
    {
        $socket = self::reservePort();
        $this->port = self::port($socket);
        fclose($socket);

        $this->directory = sys_get_temp_dir().'/deploy-http-'.bin2hex(random_bytes(8));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create the HTTP stub directory');
        }

        $this->process = proc_open(
            [PHP_BINARY, '-S', self::HOST.':'.$this->port, __DIR__.'/stub.php'],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w'],
            ],
            $pipes,
            __DIR__,
            ['DEPLOY_STUB_DIRECTORY' => $this->directory] + getenv(),
        );

        try {
            for ($attempt = 0; $attempt < 100 && is_resource($this->process); ++$attempt) {
                if (!proc_get_status($this->process)['running']) {
                    break;
                }
                $connection = @stream_socket_client('tcp://'.self::HOST.':'.$this->port, $errno, $errstr, 0.1);
                if ($connection !== false) {
                    fclose($connection);
                    return;
                }
                usleep(20_000);
            }
            throw new RuntimeException('HTTP stub did not start');
        } catch (RuntimeException $exception) {
            $this->stop();
            throw $exception;
        }
    }

    public static function reservePort()
    {
        $socket = stream_socket_server('tcp://'.self::HOST.':0', $errno, $errstr, STREAM_SERVER_BIND);
        if ($socket === false) {
            throw new RuntimeException('Could not reserve a loopback port');
        }
        return $socket;
    }

    public static function port($socket): int
    {
        return (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    }

    public function url(string $path, string $host = self::HOST): string
    {
        return 'http://'.$host.':'.$this->port.$path;
    }

    public function sawKey(#[\SensitiveParameter] string $key): bool
    {
        $file = $this->directory.'/header';
        return is_file($file) && hash_equals(hash('sha256', $key), file_get_contents($file));
    }

    public function sawRedirect(): bool
    {
        return is_file($this->directory.'/leak');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (glob($this->directory.'/*') as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }
}
