<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Support\ChallongeCaptureFiles;
use App\Dto\ChallongeSmokeFinding;
use App\Dto\ChallongeSmokeReport;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;
use App\Exception\InvalidChallongeUrlException;
use App\Service\ChallongeSmokeCheck;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The smoke check on its own, against a browser capture.
 *
 * The same check runs at the top of every read of a capture, so this command
 * exists for the occasion that cannot serve: a diagnosis, which wants the
 * whole checklist for a capture it must not import.
 *
 * It used to run against Challonge on a schedule as well, to hear about a
 * change days before an event. That ended when the bracket moved behind a
 * browser-only check in December 2026 — a server can no longer read a bracket
 * at all, so there is nothing to watch from one. A change now surfaces the
 * first time a capture is read, which is still before anything is written.
 *
 * It writes nothing, anywhere, either way.
 */
#[AsCommand(
    name: 'app:challonge-smoke',
    description: 'Checks that a browser capture of a Challonge bracket is still the shape the importer reads.',
)]
final class ChallongeSmokeCommand extends Command
{
    public function __construct(
        private readonly ChallongeCaptureFiles $captureFiles,
        private readonly ChallongeSmokeCheck $smokeCheck,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'url',
                InputArgument::REQUIRED,
                'The bracket the capture is of',
            )
            ->addOption(
                'bracket',
                null,
                InputOption::VALUE_REQUIRED,
                'The bracket.json a browser saved from the bracket page',
            )
            ->addOption(
                'group-stage',
                null,
                InputOption::VALUE_REQUIRED,
                'The group_stage.json a browser saved from the bracket page',
            )
            ->setHelp(ChallongeCaptureFiles::HELP);
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle($input, $output);

        try {
            $url = ChallongeUrl::fromString((string) $input->getArgument('url'));
            [$bracketJson, $groupStageJson] = $this->captureFiles->read($input, $url);
        } catch (InvalidChallongeUrlException|ChallongeFetchException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        return $this->report($io, $this->smokeCheck->check($bracketJson, $groupStageJson, $url->bracketUrl()));
    }

    /**
     * The whole checklist, passes included. A run that only printed the
     * failure would say what broke and nothing about how much of the capture
     * still stands, which on the day it matters is half the answer.
     */
    private function report(SymfonyStyle $io, ChallongeSmokeReport $report): int
    {
        $io->table(
            ['', 'Expected', 'What came back'],
            array_map(
                static fn (ChallongeSmokeFinding $finding): array => [
                    $finding->outcome->value,
                    $finding->expectation,
                    $finding->detail,
                ],
                $report->findings,
            ),
        );

        if (!$report->passed()) {
            $io->error($report->problem());

            return Command::FAILURE;
        }

        $io->success(sprintf('The capture of %s still reads the way the importer expects.', $report->source));

        return Command::SUCCESS;
    }
}
