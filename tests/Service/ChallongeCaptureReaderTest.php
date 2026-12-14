<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ChallongeSnapshot;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;
use App\Service\ChallongeCaptureReader;
use App\Service\ChallongeSmokeCheck;
use App\Service\ChallongeStandingsReader;
use App\Service\ChallongeStoreNormaliser;
use App\Tests\Support\ChallongeCaptures;
use PHPUnit\Framework\TestCase;

final class ChallongeCaptureReaderTest extends TestCase
{
    private const BRACKET = 'https://challonge.com/9yuqg2pi';

    public function testItReadsTheWholeBracket(): void
    {
        $snapshot = $this->read();

        self::assertSame('9yuqg2pi', $snapshot->slug);
        self::assertSame('https://challonge.com/9yuqg2pi', $snapshot->sourceUrl);
        self::assertSame(18169778, $snapshot->tournamentId);
        self::assertSame(7, $snapshot->matchCount());
        self::assertCount(2, $snapshot->stages);
        self::assertTrue($snapshot->hasStandings());
    }

    public function testItStampsTheSnapshotInUtc(): void
    {
        $snapshot = $this->read();

        self::assertSame('UTC', $snapshot->fetchedAt->getTimezone()->getName());
        self::assertEqualsWithDelta(time(), $snapshot->fetchedAt->getTimestamp(), 5);
    }

    /**
     * A subdomain's bracket keeps its subdomain, so a later verify is read
     * as being of the same bracket.
     */
    public function testItRecordsTheBracketsOwnAddress(): void
    {
        $snapshot = $this->read(url: 'https://worldbeyblade.challonge.com/co5nncw8');

        self::assertSame('https://worldbeyblade.challonge.com/co5nncw8', $snapshot->sourceUrl);
    }

    /**
     * Cloudflare's page is what a browser shows when the document is opened
     * before the bracket, and it is the likeliest thing to be pasted. It is
     * named, rather than reported as JSON broken at character one.
     */
    public function testItNamesTheBotCheckWhenOneWasPastedInstead(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('bracket.json is Cloudflare\'s "Just a moment..." page rather than the bracket. Open the bracket in a browser first');

        $this->read(bracket: ChallongeCaptures::CLOUDFLARE_PAGE);
    }

    /**
     * The smoke check runs before the parse, so a capture whose ranking stage
     * has no standings never becomes a snapshot — there would be no finishing
     * order to import out of it.
     */
    public function testItRefusesABracketWithNoStandings(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('Expected standings for the stage that orders the event');

        $this->read(
            bracket: ChallongeCaptures::bracket(ChallongeCaptures::SLUG_WITHOUT_STANDINGS),
            groupStage: ChallongeCaptures::groupStage(ChallongeCaptures::SLUG_WITHOUT_STANDINGS),
        );
    }

    /**
     * An abort says what was expected and what came back, because the whole
     * point of checking first is that somebody can act on the answer.
     */
    public function testItAbortsWithWhatChangedRatherThanAParseError(): void
    {
        $groupStage = ChallongeCaptures::decodedGroupStage();
        $groupStage['groups'][0]['match_list'] = $groupStage['groups'][0]['matches_by_round'];
        unset($groupStage['groups'][0]['matches_by_round']);

        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('The capture of https://challonge.com/9yuqg2pi is not the bracket this reads. Expected at least one match; found the group stage "Group A", whose "matches_by_round" is null.');

        $this->read(groupStage: ChallongeCaptures::encode($groupStage));
    }

    /**
     * Both documents are saved by hand, one after the other. A group stage
     * from one bracket beside the cut of another would read as a perfectly
     * good bracket of neither.
     */
    public function testItRefusesTwoDocumentsFromDifferentBrackets(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('group_stage.json and bracket.json are of different brackets: the group stage belongs to tournament 18118571, the bracket is tournament 18169778.');

        $this->read(groupStage: ChallongeCaptures::groupStage(ChallongeCaptures::REAL_SLUG));
    }

    private function read(
        ?string $bracket = null,
        ?string $groupStage = null,
        string $url = self::BRACKET,
    ): ChallongeSnapshot {
        $reader = new ChallongeCaptureReader(
            new ChallongeSmokeCheck(),
            new ChallongeStoreNormaliser(new ChallongeStandingsReader()),
        );

        return $reader->read(
            ChallongeUrl::fromString($url),
            $bracket ?? ChallongeCaptures::bracket(),
            $groupStage ?? ChallongeCaptures::groupStage(),
        );
    }
}
