<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-only

namespace App\Development;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\Source\SourceDefinition;
use Tidkula\Core\Api\Source\SyncOutcome;

#[AsCommand(name: 'tidkula:dev:fixtures', description: 'Load the fictional Olympus Mons example with current dates.')]
final class DevFixturesCommand extends Command
{
    public function __construct(
        private readonly SourceApi $sources,
        private readonly FeedApi $feed,
        private readonly FixtureTransport $transport,
    ) {
        parent::__construct();
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->feed->describe();
        } catch (CoreException) {
            $output->writeln('Run tidkula:setup before loading the development fixtures.');
            return Command::FAILURE;
        }
        $this->transport->enable(true);
        try {
            $id = $this->sources->load(new SourceDefinition(
                'https://publisher.example/date/service',
                'https://publisher.example/date',
            ));
            $result = $this->sources->sync($id);
        } finally {
            $this->transport->enable(false);
        }
        $output->writeln('Local festival fixtures: ' . $result->outcome->value . '; items=' . $result->items . '.');
        return in_array(
            $result->outcome,
            [SyncOutcome::Ok,SyncOutcome::Waiting],
            true,
        ) ? Command::SUCCESS : Command::FAILURE;
    }
}
