<?php

declare(strict_types=1);

namespace App\Command;

use App\Command\Support\ChallongeCaptureFiles;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;
use App\Exception\ChallongeSnapshotWriteException;
use App\Exception\InvalidChallongeUrlException;
use App\Service\ChallongeCaptureReader;
use App\Service\ChallongeSnapshotFiles;
use App\Service\ChallongeSnapshotWriter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Turns a browser capture of a bracket into its snapshot.
 *
 * Still called "fetch", because it is the step that brings a bracket into the
 * app — but since December 2026 a server cannot read one, so the fetching is
 * done by a browser and this reads the two documents it saved (see
 * ChallongeCapture for which, and why both).
 *
 * Deliberately writes no ledger line. The ledger is replayed offline against
 * an empty database, so a line that fetches a URL would make a replay depend
 * on Challonge still serving the same bracket a year from now. The snapshot
 * this writes is the thing the ledger will point at.
 *
 * It says nothing about a bracket that carried no standings, because it cannot
 * capture one: ChallongeCaptureReader runs the smoke check first, and a capture
 * whose ranking stage has no standings fails it. Diagnosing such a capture is
 * `app:challonge-smoke`, which writes nothing.
 */
#[AsCommand(
    name: 'app:fetch-challonge',
    description: 'Turns a browser capture of a Challonge bracket into var/data/challonge/<slug>.json.',
)]
final class FetchChallongeCommand extends Command
{
    public function __construct(
        private readonly ChallongeCaptureReader $captures,
        private readonly ChallongeCaptureFiles $captureFiles,
        private readonly ChallongeSnapshotFiles $snapshotFiles,
        private readonly ChallongeSnapshotWriter $snapshotWriter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'url',
                InputArgument::REQUIRED,
                'The bracket URL, in any shape Challonge hands out',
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
        } catch (InvalidChallongeUrlException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        $replacing = is_file($this->snapshotFiles->pathFor($url->slug));

        try {
            [$bracketJson, $groupStageJson] = $this->captureFiles->read($input, $url);

            $io->text(sprintf('Reading the capture of %s', $url->bracketUrl()));

            $snapshot = $this->captures->read($url, $bracketJson, $groupStageJson);
            $filePath = $this->snapshotWriter->write($snapshot);
        } catch (ChallongeFetchException|ChallongeSnapshotWriteException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(sprintf(
            '%s %s as %s — %d matches across %d %s (%d KB).',
            $replacing ? 'Refreshed' : 'Captured',
            $snapshot->slug,
            $filePath,
            $snapshot->matchCount(),
            count($snapshot->stages),
            1 === count($snapshot->stages) ? 'stage' : 'stages',
            (int) ceil(((int) @filesize($filePath)) / 1024),
        ));

        return Command::SUCCESS;
    }
}
