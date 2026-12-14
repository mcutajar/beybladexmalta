<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Exception\ChallongeFetchException;
use App\Service\ChallongeStandingsReader;
use PHPUnit\Framework\TestCase;

final class ChallongeStandingsReaderTest extends TestCase
{
    private ChallongeStandingsReader $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reader = new ChallongeStandingsReader();
    }

    public function testItKeepsEveryStatisticUnderTheKeyChallongeSent(): void
    {
        $standing = $this->reader->read(['kind' => 'table', 'rows' => [[
            'participant_id' => 11,
            'name' => 'Obelix',
            'active' => true,
            'user' => null,
            'members' => null,
            'rank' => 1,
            'advance' => null,
            'played' => 5,
            'wins' => 5,
            'losses' => 0,
            'ties' => 0,
            'byes' => 0,
            'values' => ['custom' => '5.0', 'median buchholz' => '8.0', 'match wins vs tied' => 0, 'points difference' => 29],
            'trend' => [],
        ]]])[0];

        self::assertSame(1, $standing->rank);
        self::assertSame('Obelix', $standing->name);
        self::assertSame(11, $standing->participantId);
        self::assertSame([
            'played' => '5',
            'wins' => '5',
            'losses' => '0',
            'ties' => '0',
            'byes' => '0',
            'custom' => '5.0',
            'median buchholz' => '8.0',
            'match wins vs tied' => '0',
            'points difference' => '29',
        ], $standing->columns);
    }

    /**
     * A null is a statistic the row does not have, the same as a column the
     * old table never rendered — not an empty string that reads as one.
     */
    public function testItLeavesOutAStatisticTheRowDoesNotHave(): void
    {
        $standing = $this->reader->read(['rows' => [[
            'rank' => 2,
            'name' => 'Obelix',
            'byes' => null,
            'values' => ['custom' => '4.0', 'median buchholz' => null],
        ]]])[0];

        self::assertSame(['custom' => '4.0'], $standing->columns);
    }

    public function testItCollectsTheMatchesEachRowLinksTo(): void
    {
        $standing = $this->reader->read(['rows' => [[
            'rank' => 1,
            'name' => 'Obelix',
            'trend' => [['result' => 'W', 'match_id' => 463345513], ['result' => 'L', 'match_id' => 463347642], ['result' => 'B', 'match_id' => null]],
        ]]])[0];

        self::assertSame([463345513, 463347642], $standing->matchIds, 'A bye is in the trend with no match behind it.');
    }

    public function testItKeepsTheAdvanceMarkerAsALabel(): void
    {
        $standing = $this->reader->read(['rows' => [['rank' => 1, 'name' => 'Obelix', 'advance' => 'advanced']]])[0];

        self::assertSame(['advanced'], $standing->labels);
        self::assertArrayNotHasKey('advance', $standing->columns);
    }

    /**
     * A blader who linked their Challonge account carries it beside their
     * name rather than in place of it, as the rendered table used to.
     */
    public function testItSeparatesALinkedAccountFromTheName(): void
    {
        $standing = $this->reader->read(['rows' => [[
            'rank' => 2,
            'name' => 'Sanya',
            'user' => ['username' => 'Sanya0207', 'url' => 'https://challonge.com/users/sanya0207', 'avatar_url' => null, 'same_name' => false],
        ]]])[0];

        self::assertSame('Sanya', $standing->name);
        self::assertSame('Sanya0207', $standing->challongeUser);
    }

    /**
     * An elimination stage states a rank and a history and nothing else, and
     * that is not a stage with something missing.
     */
    public function testAnEliminationRowHasNoStatistics(): void
    {
        $standing = $this->reader->read(['kind' => 'elimination', 'rows' => [[
            'participant_id' => 21,
            'name' => 'Obelix',
            'active' => true,
            'user' => null,
            'members' => null,
            'rank' => 1,
            'advance' => null,
            'trend' => [['result' => 'W', 'match_id' => 901]],
        ]]])[0];

        self::assertSame([], $standing->columns);
        self::assertSame([901], $standing->matchIds);
    }

    public function testAStageWithNoStandingsHasNoRows(): void
    {
        self::assertSame([], $this->reader->read([]));
    }

    public function testItRefusesARowWithNoRank(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('"rank" is missing');

        $this->reader->read(['rows' => [['name' => 'Obelix']]]);
    }

    /**
     * A list where a number belongs is the payload changing shape, and
     * flattening it into a string would hide that.
     */
    public function testItRefusesAStatisticThatIsNotANumber(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('The standings statistic "custom" is array, not a number.');

        $this->reader->read(['rows' => [['rank' => 1, 'values' => ['custom' => [5]]]]]);
    }
}
