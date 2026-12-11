<?php

declare(strict_types=1);

namespace ArchIM\AccessSymfonyBundle\Deployment;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The post-migration step of every deploy of Access: its catalogue and, until Access is installed, its first
 * administrator and its machine clients (`AccessDeployment`). Fails, naming each refusal, when Access refused some of
 * the installation; running it again completes it.
 */
#[AsCommand('archim:access:deploy', 'Replace Access\'s catalogue and register the accounts the deployment needs from the start')]
final class DeployCommand extends Command
{
    public function __construct(private readonly AccessDeployment $deployment)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $deployed = $this->deployment->deploy();
        foreach ($deployed->refused as $refusal) {
            $output->writeln('Refused: ' . $refusal);
        }
        if ($deployed->refused !== []) {
            $output->writeln('Access is installed in part; run this again once what was refused can be done.');

            return Command::FAILURE;
        }
        $output->writeln($deployed->installedBefore === null
            ? \sprintf('Access\'s catalogue is replaced, and Access is installed with the %d accounts of the configuration.', $deployed->accounts)
            : \sprintf('Access\'s catalogue is replaced. Access was installed at %s: the accounts of the configuration are left to the administrators.', $deployed->installedBefore->format(\DATE_ATOM)));

        return Command::SUCCESS;
    }
}
