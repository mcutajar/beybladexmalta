<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ChallongeSmokeFinding;
use App\Dto\ChallongeSmokeOutcome;
use App\Dto\ChallongeSmokeReport;
use App\Service\ChallongeSmokeCheck;
use App\Tests\Support\ChallongeCaptures;
use PHPUnit\Framework\TestCase;

/**
 * The check, put to the capture the fixtures hold and then to the same
 * capture with one piece taken out of it.
 *
 * The corruptions are made here rather than committed as files of their own,
 * because a corrupted fixture is only worth anything while it is otherwise
 * identical to the real one. Each is the real capture with one field renamed,
 * emptied or removed — which is the shape of the change this whole check
 * exists to survive.
 */
final class ChallongeSmokeCheckTest extends TestCase
{
    private ChallongeSmokeCheck $check;

    /**
     * @var array<string, mixed>
     */
    private array $bracket;

    /**
     * @var array<string, mixed>
     */
    private array $groupStage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->check = new ChallongeSmokeCheck();
        $this->bracket = ChallongeCaptures::decodedBracket();
        $this->groupStage = ChallongeCaptures::decodedGroupStage();
    }

    public function testTheFixtureBracketPassesEveryExpectation(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), ChallongeCaptures::groupStage(), 'the fixture');

        self::assertTrue($report->passed(), $report->problem());
        self::assertSame('', $report->problem());

        foreach ($report->findings as $finding) {
            self::assertSame(ChallongeSmokeOutcome::Passed, $finding->outcome, $finding->expectation);
        }
    }

    /**
     * A passing run still says what it read, so a change that is not a failure
     * — a round fewer, a standings table half the size — is visible to
     * whoever runs it.
     */
    public function testAPassingRunSaysWhatItFound(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), ChallongeCaptures::groupStage(), 'the fixture');

        self::assertSame(
            [
                '10 KB carrying requested_plotter, tournament, rounds, third_place_match, consolation_matches, matches_by_round, participants, module_standings.',
                '1 group.',
                'tournament 18169778, complete, with tournament_type "single elimination".',
                '2 in the group stage "Group A".',
                '3 across 2 rounds of the group stage "Group A".',
                '8 matches: 8 name two entrants, 7 carry a winner and a scoreline.',
                '4 rows for the group stage "Group A".',
            ],
            array_map(static fn (ChallongeSmokeFinding $finding): string => $finding->detail, $report->findings),
        );
    }

    /**
     * The real capture, verbatim from Challonge.
     */
    public function testARealCapturePasses(): void
    {
        $report = $this->check->check(
            ChallongeCaptures::bracket(ChallongeCaptures::REAL_SLUG),
            ChallongeCaptures::groupStage(ChallongeCaptures::REAL_SLUG),
            'vcxocrcg',
        );

        self::assertTrue($report->passed(), $report->problem());
    }

    public function testABracketWithNoGroupStageSaysSo(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), '{"groups":[]}', 'the fixture');

        self::assertSame('no group stage.', $report->findings[1]->detail);
        self::assertSame('2 in the bracket.', $report->findings[3]->detail);
    }

    public function testItRefusesADocumentThatIsNotJson(): void
    {
        $report = $this->check->check('<html><body>Nothing to see.</body></html>', ChallongeCaptures::groupStage(), 'the fixture');

        self::assertSame('a bracket.json that decodes as a JSON object', $this->failureOf($report)->expectation);
        self::assertStringStartsWith('that bracket.json is not JSON:', $this->failureOf($report)->detail);
    }

    public function testItRefusesAnEmptyDocument(): void
    {
        self::assertSame('that bracket.json is empty.', $this->failureOf($this->check->check('   ', ChallongeCaptures::groupStage(), 'the fixture'))->detail);
    }

    /**
     * The one failure that is not a change of shape: the document was opened
     * before the bracket, and Cloudflare answered instead. The check says
     * which of the two it is rather than leaving somebody to guess.
     */
    public function testItNamesABotCheckStandingInForTheBracket(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), ChallongeCaptures::CLOUDFLARE_PAGE, 'the fixture');

        self::assertSame('a group_stage.json that decodes as a JSON object listing its groups', $this->failureOf($report)->expectation);
        self::assertStringContainsString('Cloudflare', $this->failureOf($report)->detail);
        self::assertStringContainsString('Open the bracket in a browser first', $this->failureOf($report)->detail);
    }

    /**
     * The two documents are told apart by their contents rather than trusted
     * to be in the right boxes: `bracket.json` pasted twice has no `groups`.
     */
    public function testItRefusesTheBracketPastedWhereTheGroupStageBelongs(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), ChallongeCaptures::bracket(), 'the fixture');

        self::assertSame('a group_stage.json that decodes as a JSON object listing its groups', $this->failureOf($report)->expectation);
        self::assertStringStartsWith('a document whose "groups" is null; it holds requested_plotter, tournament', $this->failureOf($report)->detail);
    }

    /**
     * Everything after the two documents is looked for independently, so the
     * first broken field does not hide the next one. The documents themselves
     * are a prerequisite, and what could not be read is said to be unread
     * rather than reported as five more failures.
     */
    public function testAnUnreadableDocumentLeavesTheRestUnread(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), 'not json', 'the fixture');

        self::assertCount(7, $report->findings);
        self::assertSame(
            [
                ChallongeSmokeOutcome::Passed,
                ChallongeSmokeOutcome::Failed,
                ChallongeSmokeOutcome::NotRun,
                ChallongeSmokeOutcome::NotRun,
                ChallongeSmokeOutcome::NotRun,
                ChallongeSmokeOutcome::NotRun,
                ChallongeSmokeOutcome::NotRun,
            ],
            array_map(static fn (ChallongeSmokeFinding $finding): ChallongeSmokeOutcome => $finding->outcome, $report->findings),
        );
    }

    public function testItRefusesATournamentWithNoType(): void
    {
        unset($this->bracket['tournament']['tournament_type']);

        $report = $this->checkTheCapture();

        self::assertSame('a tournament with an id and a format', $this->failureOf($report)->expectation);
        self::assertSame('a tournament whose "tournament_type" is null.', $this->failureOf($report)->detail);
    }

    public function testItRefusesABracketWithNoRounds(): void
    {
        $this->groupStage['groups'][0]['rounds'] = [];

        $report = $this->checkTheCapture();

        self::assertSame('at least one round', $this->failureOf($report)->expectation);
        self::assertSame('the group stage "Group A", whose "rounds" is empty.', $this->failureOf($report)->detail);
    }

    public function testItRefusesABracketWhoseMatchesAreGone(): void
    {
        $this->groupStage['groups'][0]['matches_by_round'] = [];

        $report = $this->checkTheCapture();

        self::assertSame('at least one match', $this->failureOf($report)->expectation);
        self::assertSame('the group stage "Group A", whose "matches_by_round" holds no matches.', $this->failureOf($report)->detail);
    }

    /**
     * The rename this is really watching for. A field that disappeared would
     * otherwise read as null all the way down and produce a snapshot quietly
     * missing every scoreline.
     */
    public function testItNamesTheMatchFieldThatWentMissing(): void
    {
        $match = &$this->groupStage['groups'][0]['matches_by_round']['1'][0];
        $match['score_line'] = $match['scores'];
        unset($match['scores']);

        $report = $this->checkTheCapture();

        self::assertSame('matches carrying an id, two named entrants, the scores and a winner', $this->failureOf($report)->expectation);
        self::assertStringContainsString('carrying no "scores" field', $this->failureOf($report)->detail);
        self::assertStringContainsString('score_line', $this->failureOf($report)->detail);
    }

    public function testItRefusesAMatchWhoseWinnerIsNoLongerANumber(): void
    {
        $this->groupStage['groups'][0]['matches_by_round']['1'][0]['winner_id'] = 'Obelix';

        self::assertStringContainsString('whose "winner_id" is string', $this->failureOf($this->checkTheCapture())->detail);
    }

    /**
     * `id` is the one field ChallongeStoreNormaliser throws outright on, so a
     * rename of it would otherwise reach an import as the bare parse error
     * this whole check exists to arrive ahead of.
     */
    public function testItNamesAMatchIdThatWentMissing(): void
    {
        $match = &$this->groupStage['groups'][0]['matches_by_round']['1'][0];
        $match['match_id'] = $match['id'];
        unset($match['id']);

        $report = $this->checkTheCapture();

        self::assertStringContainsString('carrying no "id" field', $this->failureOf($report)->detail);
        self::assertStringContainsString('match_id', $this->failureOf($report)->detail);
    }

    /**
     * The expensive one. A match names its players by id and the stage lists
     * them once; an id the list does not hold is an entrant who would vanish
     * from the stage without a word.
     */
    public function testItRefusesAPlayerTheStageDoesNotList(): void
    {
        $this->groupStage['groups'][0]['matches_by_round']['1'][0]['player1_id'] = 999;

        $report = $this->checkTheCapture();

        self::assertSame('matches carrying an id, two named entrants, the scores and a winner', $this->failureOf($report)->expectation);
        self::assertStringContainsString('whose player1 (999) is not in the stage\'s "participants"', $this->failureOf($report)->detail);
    }

    /**
     * And the same rule where the player is still carried whole, as the
     * third-place playoff's are: an entrant is an id and a name together.
     */
    public function testItRefusesAnEntrantCarryingHalfAnIdentity(): void
    {
        $player = &$this->bracket['third_place_match']['player1'];
        $player['participant_uid'] = $player['id'];
        unset($player['id']);

        $report = $this->checkTheCapture();

        self::assertStringContainsString('but carries no numeric "id"', $this->failureOf($report)->detail);
        self::assertStringContainsString('participant_uid', $this->failureOf($report)->detail);
    }

    public function testItRefusesAnEntrantWithNoNameLeft(): void
    {
        foreach ($this->groupStage['groups'][0]['participants'] as $id => $entrant) {
            $this->groupStage['groups'][0]['participants'][$id]['name'] = $entrant['display_name'];
            unset($this->groupStage['groups'][0]['participants'][$id]['display_name']);
        }

        self::assertStringContainsString('carries no "display_name"', $this->failureOf($this->checkTheCapture())->detail);
    }

    /**
     * And the other half of that rule: a slot nobody has reached yet is null in
     * every bracket with a cut. An empty slot is a bracket mid-event, not a
     * change of shape.
     */
    public function testAnUnfilledSlotIsOrdinary(): void
    {
        $this->groupStage['groups'][0]['matches_by_round']['2'][0]['player1_id'] = null;

        $report = $this->checkTheCapture();

        self::assertTrue($report->passed(), $report->problem());
        self::assertSame('8 matches: 7 name two entrants, 7 carry a winner and a scoreline.', $report->findings[5]->detail);
    }

    /**
     * A rename that stayed self-consistent — every player reference going at
     * once — would leave a bracket in which nobody plays anybody, which is not
     * a bracket.
     */
    public function testItRefusesABracketInWhichNobodyPlaysAnybody(): void
    {
        foreach ($this->groupStage['groups'][0]['matches_by_round'] as $round => $matches) {
            foreach (array_keys($matches) as $position) {
                $this->groupStage['groups'][0]['matches_by_round'][$round][$position]['player1_id'] = null;
                $this->groupStage['groups'][0]['matches_by_round'][$round][$position]['player2_id'] = null;
            }
        }

        unset($this->bracket['matches_by_round'], $this->bracket['consolation_matches'], $this->bracket['third_place_match']);

        self::assertStringContainsString('not one of which names two entrants', $this->failureOf($this->checkTheCapture())->detail);
    }

    public function testItRefusesABracketWithNoStandings(): void
    {
        $report = $this->check->check(
            ChallongeCaptures::bracket(ChallongeCaptures::SLUG_WITHOUT_STANDINGS),
            ChallongeCaptures::groupStage(ChallongeCaptures::SLUG_WITHOUT_STANDINGS),
            'the fixture',
        );

        self::assertSame('standings for the stage that orders the event', $this->failureOf($report)->expectation);
        self::assertStringContainsString('the group stage "Group A" with no standings at all', $this->failureOf($report)->detail);
    }

    /**
     * Standings that are still sent but hold nothing are the same problem
     * arriving quietly, and are the one a capture would otherwise write.
     */
    public function testItRefusesStandingsWithNoRows(): void
    {
        $this->groupStage['groups'][0]['standings']['rows'] = [];

        $report = $this->checkTheCapture();

        self::assertSame('standings for the stage that orders the event', $this->failureOf($report)->expectation);
        self::assertSame('standings for the group stage "Group A" with no rows in them.', $this->failureOf($report)->detail);
    }

    public function testItRefusesARowWithNoRank(): void
    {
        $this->groupStage['groups'][0]['standings']['rows'][2]['position'] = $this->groupStage['groups'][0]['standings']['rows'][2]['rank'];
        unset($this->groupStage['groups'][0]['standings']['rows'][2]['rank']);

        self::assertStringContainsString('row 3 carries no whole-number "rank"', $this->failureOf($this->checkTheCapture())->detail);
    }

    /**
     * Where the standings are is the one thing that depends on the shape the
     * bracket claims to be: a group carries its own, and a bracket with no
     * groups is ranked by `bracket.json`'s `module_standings`.
     */
    public function testAOneStageBracketIsCheckedAgainstTheModulesStandings(): void
    {
        $this->bracket['module_standings'] = $this->groupStage['groups'][0]['standings'];
        $this->groupStage = ['groups' => []];

        $report = $this->checkTheCapture();

        self::assertTrue($report->passed(), $report->problem());
        self::assertSame('4 rows for the bracket.', $report->findings[6]->detail);
    }

    public function testAOneStageBracketWithNoModuleStandingsIsRefused(): void
    {
        unset($this->bracket['module_standings']);
        $this->groupStage = ['groups' => []];

        self::assertStringContainsString('the bracket with no standings at all', $this->failureOf($this->checkTheCapture())->detail);
    }

    /**
     * The sentence a capture is refused with.
     */
    public function testTheProblemSaysWhatWasExpectedAndWhatCameBack(): void
    {
        $report = $this->check->check(ChallongeCaptures::bracket(), '{"groups":"none"}', 'https://challonge.com/fixture1');

        self::assertSame(
            'The capture of https://challonge.com/fixture1 is not the bracket this reads. Expected a group_stage.json that decodes as a JSON object listing its groups; found a document whose "groups" is string; it holds groups.',
            $report->problem(),
        );
    }

    private function checkTheCapture(): ChallongeSmokeReport
    {
        return $this->check->check(
            ChallongeCaptures::encode($this->bracket),
            ChallongeCaptures::encode($this->groupStage),
            'the fixture',
        );
    }

    private function failureOf(ChallongeSmokeReport $report): ChallongeSmokeFinding
    {
        $failure = $report->failure();

        self::assertNotNull($failure, 'The capture was expected to fail the smoke check.');

        return $failure;
    }
}
