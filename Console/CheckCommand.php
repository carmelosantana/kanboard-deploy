<?php

namespace Kanboard\Plugin\Deploy\Console;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Backend\BackendException;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Kanboard\Plugin\Deploy\Model\KeyUnavailable;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class CheckCommand extends Command
{
    public function __construct(private readonly Container $container)
    {
        parent::__construct('deploy:check');
    }

    protected function configure(): void
    {
        $this->setDescription('Check a Deploy connection and list its services')
            ->addArgument('connection_id', InputArgument::REQUIRED, 'Deploy connection ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = filter_var($input->getArgument('connection_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            if ($id === false) {
                throw new InvalidArgumentException('unknown connection');
            }
            $check = (new ConnectionChecker($this->container))->check($id);
        } catch (InvalidArgumentException) {
            $output->writeln('unknown connection');

            return self::INVALID;
        }

        if ($check['status'] !== 'ok') {
            return $this->fail($output, $check['status']);
        }

        $connection = $this->container['deployConnections']->getById($id);
        if ($connection === null) {
            $output->writeln('unknown connection');

            return self::INVALID;
        }

        try {
            $key = $this->container['deployKeySource']->key($connection['vault_ref'], 'deploy:check');
            $backend = $this->container['deployBackends']->get($connection['backend'], $connection, $key);
            $tree = $backend->tree();
        } catch (KeyUnavailable) {
            return $this->fail($output, 'key_unavailable');
        } catch (BackendException $e) {
            return $this->fail($output, match ($e->reason()) {
                'rate_limited', 'unauthorized' => $e->reason(),
                'timeout', 'unreachable' => 'unreachable',
                default => 'bad_response',
            });
        } catch (Throwable) {
            return $this->fail($output, 'bad_response');
        }

        $output->writeln([
            'status: ok',
            'version: '.$check['result']->version,
            'role: '.$check['result']->role,
        ]);
        foreach ($tree->entries as $service) {
            $line = sprintf(
                '%s / %s / %s %s (%s)',
                $service['project_name'],
                $service['environment_name'],
                $service['service_kind'],
                $service['service_name'],
                $service['service_id'],
            );
            $line = preg_replace('/[\x00-\x1f\x7f]/', ' ', $line);
            $output->writeln(str_replace($key, '[redacted]', $line), OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }

    private function fail(OutputInterface $output, string $status): int
    {
        $output->writeln('status: '.$status);

        return self::FAILURE;
    }
}
