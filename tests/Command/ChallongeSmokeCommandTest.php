<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Tests\Support\ChallongeCaptures;
use App\Tests\Support\ConsoleTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The smoke check as somebody runs it: against a browser capture saved on
 * disk, which is the only way a bracket reaches the app.
 */
final class ChallongeSmokeCommandTest extends ConsoleTestCase
{
    public function testAGoodCapturePassesEveryExpectation(): void
    {
        $tester = $this->check();

        self::assertCommandExited($tester, Command::SUCCESS);
        self::assertCommandSaid($tester, 'still reads the way the importer expects');
        self::assertCommandSaid($tester, 'a bracket.json that decodes as a JSON object');
        self::assertCommandSaid($tester, 'standings for the stage that orders the event');
    }

    /**
     * The whole checklist, not just the verdict: on the day this fails, the
     * expectations either side of the failure are what say how much of the
     * capture is still the shape we knew.
     */
    public function testItListsEveryExpectationItChecked(): void
    {
        $tester = $this->check();

        foreach ([
            'a group_stage.json that decodes as a JSON object listing its groups',
            'a tournament with an id and a format',
            'at least one round',
            'at least one match',
            'matches carrying an id, two named entrants, the scores and a winner',
        ] as $expectation) {
            self::assertCommandSaid($tester, $expectation);
        }
    }

    public function testACaptureWithNoStandingsFails(): void
    {
        $tester = $this->check(ChallongeCaptures::SLUG_WITHOUT_STANDINGS);

        self::assertCommandExited($tester, Command::FAILURE);
        self::assertCommandSaid($tester, 'Expected standings for the stage that orders the event');
    }

    /**
     * A missing option is answered with the address the document is saved
     * from, for the bracket in hand, because that is the next question.
     */
    public function testItSaysWhereAMissingDocumentIsSavedFrom(): void
    {
        $tester = $this->executeCommand([
            'url' => 'https://challonge.com/'.ChallongeCaptures::SLUG,
            '--bracket' => ChallongeCaptures::bracketPath(),
        ]);

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'Pass --group-stage with the group_stage.json a browser saved from https://challonge.com/api/iris/tournament/group_stage.json?url=fixture1&embed=1.');
    }

    public function testItSaysSoWhenThereIsNoFileAtThePathItWasGiven(): void
    {
        $tester = $this->executeCommand([
            'url' => 'https://challonge.com/'.ChallongeCaptures::SLUG,
            '--bracket' => ChallongeCaptures::bracketPath().'.missing',
            '--group-stage' => ChallongeCaptures::groupStagePath(),
        ]);

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'There is no readable bracket.json at');
    }

    public function testItRejectsSomethingThatIsNotABracketUrl(): void
    {
        $tester = $this->executeCommand(['url' => 'https://example.com/9yuqg2pi', ...ChallongeCaptures::options()]);

        self::assertCommandExited($tester, Command::INVALID);
        self::assertCommandSaid($tester, 'is not a Challonge URL');
    }

    /**
     * Checking a capture must not write one.
     */
    public function testItCapturesNothing(): void
    {
        $this->check();

        self::assertFileDoesNotExist(sprintf('%s/var/data/challonge/%s.json', self::projectDir(), ChallongeCaptures::SLUG));
        self::assertLedgerIsEmpty();
    }

    #[\Override]
    protected static function commandName(): string
    {
        return 'app:challonge-smoke';
    }

    private function check(string $slug = ChallongeCaptures::SLUG): CommandTester
    {
        return $this->executeCommand(['url' => 'https://challonge.com/'.$slug, ...ChallongeCaptures::options($slug)]);
    }
}
