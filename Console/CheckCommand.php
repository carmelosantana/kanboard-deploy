<?php

namespace Kanboard\Plugin\Deploy\Console;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Model\ConnectionChecker;
use Pimple\Container;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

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
            $check = (new ConnectionChecker($this->container))->check($id, includeTree: true);
        } catch (InvalidArgumentException) {
            $output->writeln('unknown connection');

            return self::INVALID;
        }

        $status = $check['status'];
        if (!in_array($status, ['ok', 'warn_owner_key'], true)) {
            $output->writeln('status: '.$status);

            return self::FAILURE;
        }

        $output->writeln([
            'status: '.$status,
            'version: '.$check['result']->version,
            'role: '.$check['result']->role,
        ]);
        foreach ($check['tree']->entries as $service) {
            $line = sprintf(
                '%s / %s / %s %s (%s)',
                $service['project_name'],
                $service['environment_name'],
                $service['service_kind'],
                $service['service_name'],
                $service['service_id'],
            );
            $line = preg_replace('/[\x00-\x1f\x7f]/', ' ', $line);
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        if ($status === 'warn_owner_key') {
            $output->writeln('warning: the key belongs to an owner or admin; use a dedicated member user');
        }

        return self::SUCCESS;
    }
}
