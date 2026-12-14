<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Dto\ChallongeSnapshot;
use App\Tests\Support\ChallongeCaptures;
use App\Tests\Support\ConsoleTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Drives the capture end to end from the documents in
 * tests/Fixtures/challonge/captures/, so the real smoke check, reader and
 * writer all run.
 */
final class FetchChallongeCommandTest extends ConsoleTestCase
{
    public function testItCapturesABracket(): void
    {
        $tester = $this->fetch(ChallongeCaptures::SLUG);

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertCommandSaid($tester, 'Captured fixture1');
        self::assertCommandSaid($tester, '7 matches across 2 stages');
        self::assertFileExists($this->snapshotPath(ChallongeCaptures::SLUG));
    }

    public function testTheSnapshotHoldsTheBracketAndWhereItCameFrom(): void
    {
        $this->fetch(ChallongeCaptures::SLUG);

        $snapshot = json_decode(
            (string) file_get_contents($this->snapshotPath(ChallongeCaptures::SLUG)),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($snapshot);
        self::assertSame('fixture1', $snapshot['slug']);
        self::assertSame('https://challonge.com/fixture1', $snapshot['source_url']);
        self::assertSame(ChallongeSnapshot::VERSION, $snapshot['version']);
        self::assertSame(
            ['id' => 18169778, 'type' => 'single elimination', 'state' => 'complete', 'is_team' => false],
            $snapshot['tournament'],
        );
        self::assertIsArray($snapshot['stages']);
        self::assertCount(2, $snapshot['stages']);
    }

    /**
     * The whole point of the snapshot is that a replay never reads Challonge,
     * so the capture itself is not a replayable step and writes no ledger line.
     */
    public function testItWritesNoLedgerLine(): void
    {
        $tester = $this->fetch(ChallongeCaptures::SLUG);

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertLedgerIsEmpty();
    }

    /**
     * Nothing Challonge sends only the embed — portraits, checksums, chat
     * flags — survives into the file.
     */
    public function testTheSnapshotHoldsNoneOfTheNoise(): void
    {
        $this->fetch(ChallongeCaptures::SLUG);

        $written = (string) file_get_contents($this->snapshotPath(ChallongeCaptures::SLUG));

        foreach (['portrait_url', 'md5', 'has_chat', 'quick_added', 'scorecard_html', 'underway_at', 'avatar_url', 'requested_plotter', 'trend'] as $noise) {
            self::assertStringNotContainsString($noise, $written);
        }
    }

    public function testItSaysWhenItIsReplacingAnEarlierCapture(): void
    {
        $this->fetch(ChallongeCaptures::SLUG);

        self::assertCommandSaid($this->fetch(ChallongeCaptures::SLUG), 'Refreshed fixture1');
    }

    public function testItTakesTheInviteLinkShapeToo(): void
    {
        $tester = $this->executeCommand(['url' => 'https://challonge.com/vi/fixture1', ...ChallongeCaptures::options()]);

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertFileExists($this->snapshotPath(ChallongeCaptures::SLUG));
    }

    /**
     * The smoke check runs before anything is parsed or written, so a capture
     * that cannot be ranked is refused rather than written and found wanting
     * later. `app:challonge-smoke` is how such a capture is looked at.
     */
    public function testABracketThatCarriedNoStandingsIsRefused(): void
    {
        $tester = $this->fetch(ChallongeCaptures::SLUG_WITHOUT_STANDINGS);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'Expected standings for the stage that orders the event');
        self::assertFileDoesNotExist($this->snapshotPath(ChallongeCaptures::SLUG_WITHOUT_STANDINGS));
    }

    public function testItRejectsSomethingThatIsNotABracketUrl(): void
    {
        $tester = $this->executeCommand(['url' => 'https://example.com/9yuqg2pi', ...ChallongeCaptures::options()]);

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'is not a Challonge URL');
    }

    /**
     * The likeliest mistake: the document opened before the bracket was, so
     * Cloudflare's page was saved instead of the JSON.
     */
    public function testACloudflarePageLeavesNoSnapshot(): void
    {
        $page = $this->temporaryFile(ChallongeCaptures::CLOUDFLARE_PAGE);

        $tester = $this->executeCommand([
            'url' => 'https://challonge.com/'.ChallongeCaptures::SLUG,
            '--bracket' => $page,
            '--group-stage' => ChallongeCaptures::groupStagePath(),
        ]);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'Cloudflare');
        self::assertFileDoesNotExist($this->snapshotPath(ChallongeCaptures::SLUG));
    }

    /**
     * Both documents, every time: leaving out the group stage would leave a
     * Swiss stage out of the snapshot without a word.
     */
    public function testItWillNotCaptureHalfABracket(): void
    {
        $tester = $this->executeCommand([
            'url' => 'https://challonge.com/'.ChallongeCaptures::SLUG,
            '--bracket' => ChallongeCaptures::bracketPath(),
        ]);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'Pass --group-stage');
        self::assertFileDoesNotExist($this->snapshotPath(ChallongeCaptures::SLUG));
    }

    #[\Override]
    protected static function commandName(): string
    {
        return 'app:fetch-challonge';
    }

    /**
     * `var/data/challonge/` is tracked by git, so every snapshot a test writes
     * has to go again afterwards.
     *
     * @return list<string>
     */
    #[\Override]
    protected function artifactPaths(): array
    {
        return [
            ...parent::artifactPaths(),
            ...array_map(
                $this->snapshotPath(...),
                [
                    ChallongeCaptures::SLUG,
                    ChallongeCaptures::SLUG_WITHOUT_STANDINGS,
                ],
            ),
            ...$this->temporaryFiles,
        ];
    }

    /**
     * @var list<string>
     */
    private array $temporaryFiles = [];

    private function temporaryFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'capture');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function snapshotPath(string $slug): string
    {
        return sprintf('%s/var/data/challonge/%s.json', self::projectDir(), $slug);
    }

    private function fetch(string $slug): CommandTester
    {
        return $this->executeCommand(['url' => 'https://challonge.com/'.$slug, ...ChallongeCaptures::options($slug)]);
    }
}
