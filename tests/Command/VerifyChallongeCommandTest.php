<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Dto\ChallongeUrl;
use App\Service\ChallongeCaptureReader;
use App\Service\ChallongeSnapshotWriter;
use App\Tests\Support\ChallongeCaptures;
use App\Tests\Support\ConsoleTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The check that a bracket is still what we captured, against the captures in
 * tests/Fixtures/challonge/captures/ — so the real smoke check, reader and
 * differ all run.
 */
final class VerifyChallongeCommandTest extends ConsoleTestCase
{
    /**
     * The one thing that always differs between a capture and a re-fetch, and
     * the reason `git diff` cannot answer this question.
     */
    public function testAnUnchangedBracketHasNothingToReport(): void
    {
        $this->capture();

        $tester = $this->verify(ChallongeCaptures::SLUG);

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertCommandSaid($tester, 'fixture1 is what was captured on');
        self::assertCommandSaid($tester, '7 matches across 2 stages, unchanged.');
    }

    public function testItNamesWhatTheBracketHasChanged(): void
    {
        $this->capture();
        $this->editTheCapture(static function (array $snapshot): array {
            $snapshot['stages'][0]['participants'][0]['name'] = 'Somebody Else';

            return $snapshot;
        });

        $tester = $this->verify(ChallongeCaptures::SLUG);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'fixture1 has changed in 1 place since it was captured on');
        self::assertCommandSaid($tester, 'stages[0].participants[0].name: "Somebody Else" is now');
    }

    /**
     * Refreshing the record is still `app:fetch-challonge`, deliberately:
     * overwriting a capture is a decision somebody makes after reading this.
     */
    public function testItWritesNothingEitherWay(): void
    {
        $this->capture();
        $captured = (string) file_get_contents($this->snapshotPath());

        $this->verify(ChallongeCaptures::SLUG);

        self::assertSame($captured, file_get_contents($this->snapshotPath()));
        self::assertLedgerIsEmpty();
    }

    public function testItTakesAUrlAsWellAsASlug(): void
    {
        $this->capture();

        self::assertCommandExited($this->verify('https://challonge.com/vi/fixture1'), Command::SUCCESS);
    }

    /**
     * Every snapshot made before December 2026 came from the old `/module`
     * page, whose standings were a rendered table rather than JSON. Comparing
     * those row by row against a capture would report every statistic as
     * changed, so they are left out — and everything that is the same fact
     * either way is still compared, and still agrees. This is the real 23
     * August snapshot against the same bracket captured in December.
     */
    public function testASnapshotFromTheOldRouteIsComparedOnEverythingButItsStandings(): void
    {
        $tester = $this->verify(ChallongeCaptures::REAL_SLUG);

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertCommandSaid($tester, 'vcxocrcg was captured from the old /module page');
        self::assertCommandSaid($tester, 'vcxocrcg is what was captured on');
    }

    public function testItAsksForTheCaptureWhenNoneWasGiven(): void
    {
        $this->capture();

        $tester = $this->executeCommand(['bracket' => ChallongeCaptures::SLUG]);

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'Pass --bracket with the bracket.json a browser saved from https://challonge.com/api/iris/tournament/bracket.json?url=fixture1&embed=1.');
    }

    /**
     * There is nothing to verify a bracket against until it has been
     * captured once.
     */
    public function testItSaysWhenTheBracketWasNeverCaptured(): void
    {
        $tester = $this->verify('nosuchbracket');

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'Capture the bracket first with app:fetch-challonge.');
    }

    /**
     * A capture that is not the shape this reads is a failure, and not one
     * this command can describe field by field.
     */
    public function testACaptureThatDoesNotReadIsAFailure(): void
    {
        $this->capture();

        $tester = $this->executeCommand([
            'bracket' => ChallongeCaptures::SLUG,
            ...ChallongeCaptures::options(ChallongeCaptures::SLUG_WITHOUT_STANDINGS),
        ]);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'Expected standings for the stage that orders the event');
    }

    #[\Override]
    protected static function commandName(): string
    {
        return 'app:verify-challonge';
    }

    /**
     * `var/data/challonge/` is tracked by git, so a snapshot a test captures
     * has to go again afterwards.
     *
     * @return list<string>
     */
    #[\Override]
    protected function artifactPaths(): array
    {
        return [
            ...parent::artifactPaths(),
            $this->snapshotPath(),
        ];
    }

    /**
     * Captures the fixture bracket the way `app:fetch-challonge` would.
     */
    private function capture(): void
    {
        $this->service(ChallongeSnapshotWriter::class)->write(
            $this->service(ChallongeCaptureReader::class)->read(
                ChallongeUrl::fromString('https://challonge.com/'.ChallongeCaptures::SLUG),
                ChallongeCaptures::bracket(),
                ChallongeCaptures::groupStage(),
            ),
        );
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $edit
     */
    private function editTheCapture(callable $edit): void
    {
        $snapshot = json_decode((string) file_get_contents($this->snapshotPath()), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($snapshot);

        file_put_contents(
            $this->snapshotPath(),
            json_encode($edit($snapshot), \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT),
        );
    }

    private function snapshotPath(string $slug = ChallongeCaptures::SLUG): string
    {
        return sprintf('%s/var/data/challonge/%s.json', self::projectDir(), $slug);
    }

    /**
     * Verifies against the capture of the same bracket, which for the fixture
     * is the capture the snapshot was made from.
     */
    private function verify(string $bracket): CommandTester
    {
        $slug = ChallongeUrl::isSlug($bracket) ? $bracket : ChallongeUrl::fromString($bracket)->slug;

        return $this->executeCommand([
            'bracket' => $bracket,
            ...(is_dir(dirname(ChallongeCaptures::bracketPath($slug))) ? ChallongeCaptures::options($slug) : []),
        ]);
    }
}
