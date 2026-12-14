<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ChallongeCapture;
use App\Dto\ChallongeMatch;
use App\Dto\ChallongeParticipant;
use App\Dto\ChallongeSnapshot;
use App\Dto\ChallongeStage;
use App\Dto\ChallongeStageKind;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;
use App\Service\ChallongeSnapshotFiles;
use App\Service\ChallongeSnapshotReader;
use App\Service\ChallongeStandingsReader;
use App\Service\ChallongeStoreNormaliser;
use App\Tests\Support\ChallongeCaptures;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

final class ChallongeStoreNormaliserTest extends TestCase
{
    private ChallongeStoreNormaliser $normaliser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->normaliser = new ChallongeStoreNormaliser(new ChallongeStandingsReader());
    }

    /**
     * Challonge puts the Swiss rounds in `group_stage.json` and the cut in
     * `bracket.json`. Here they are one list, in the order they were played.
     */
    public function testItFlattensATwoStageBracketIntoGroupThenFinal(): void
    {
        $snapshot = $this->normaliseFixture();

        self::assertSame(
            [ChallongeStageKind::Group, ChallongeStageKind::Final],
            array_map(static fn (ChallongeStage $stage): ChallongeStageKind => $stage->kind, $snapshot->stages),
        );

        self::assertSame('swiss', $snapshot->stages[0]->format);
        self::assertSame('Group A', $snapshot->stages[0]->name);
        self::assertSame('single elimination', $snapshot->stages[1]->format);
    }

    /**
     * A Swiss-only or round-robin bracket has no groups: the top level is the
     * whole tournament, so calling it a final stage would be a lie.
     */
    public function testABracketWithOneStageIsNeitherAGroupNorAFinal(): void
    {
        $snapshot = $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'round robin', 'state' => 'complete'],
            'matches_by_round' => ['1' => [$this->match(1)]],
            'participants' => $this->entrants(),
        ]);

        self::assertCount(1, $snapshot->stages);
        self::assertSame(ChallongeStageKind::Single, $snapshot->stages[0]->kind);
        self::assertSame('round robin', $snapshot->stages[0]->format);
    }

    public function testItKeepsTheRoundTitles(): void
    {
        $rounds = $this->normaliseFixture()->stages[1]->rounds;

        self::assertSame([1, 2], array_map(static fn ($round): int => $round->number, $rounds));
        self::assertSame(['Semifinals', 'Finals'], array_map(static fn ($round): ?string => $round->title, $rounds));
    }

    /**
     * A match in `matches_by_round` names its players by id, and the stage
     * lists them once. The snapshot has always held the whole player, so the
     * id is looked up rather than copied.
     */
    public function testItLooksUpThePlayersAMatchNamesById(): void
    {
        $final = $this->normaliseFixture()->stages[1];
        $semifinal = $this->matchWithId($final, 901);

        self::assertSame([21, 24], [$semifinal->player1Id, $semifinal->player2Id]);
        self::assertSame(
            [[21, 'Obelix'], [22, 'Sanya0207'], [23, 'Guy "The {Bracket}" \o/'], [24, 'giglio15 (invitation pending)']],
            array_map(static fn (ChallongeParticipant $p): array => [$p->id, $p->name], $final->participants),
        );
    }

    /**
     * An id the stage's map does not hold is kept as a bare id rather than
     * dropped, so the match still says somebody played in it. The smoke
     * check refuses a capture like that before it gets here; this is the
     * floor under it.
     */
    public function testAnIdTheStageDoesNotListIsKeptRatherThanDropped(): void
    {
        $match = $this->match(1);
        $match['player2_id'] = 99;

        $snapshot = $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'swiss', 'state' => 'complete'],
            'matches_by_round' => ['1' => [$match]],
            'participants' => $this->entrants(),
        ]);

        self::assertSame(99, $snapshot->stages[0]->matches[0]->player2Id);
        self::assertSame([11], array_map(static fn (ChallongeParticipant $p): int => $p->id, $snapshot->stages[0]->participants));
    }

    /**
     * The third-place playoff hangs off the store on its own rather than
     * sitting in `matches_by_round`, so a normaliser that only walked the
     * rounds would lose one match in every bracket that has a cut.
     */
    public function testItPicksUpTheThirdPlacePlayoff(): void
    {
        $final = $this->normaliseFixture()->stages[1];

        $playoff = $this->matchWithId($final, 903);

        self::assertTrue($playoff->consolation);
        self::assertSame('3P', $playoff->identifier);
        self::assertSame(0, $playoff->round);

        self::assertSame(
            [false, false, false, true],
            array_map(static fn (ChallongeMatch $match): bool => $match->consolation, $final->matches),
            'The playoff belongs after the final, and flagged, so it is never mistaken for it.',
        );
    }

    public function testItDoesNotCountTheSamePlayoffTwice(): void
    {
        $final = $this->normaliseFixture()->stages[1];

        $ids = array_map(static fn (ChallongeMatch $match): int => $match->id, $final->matches);

        self::assertSame($ids, array_unique($ids));
    }

    public function testItKeepsEveryGameOfAMultiGameMatch(): void
    {
        $match = $this->matchWithId($this->normaliseFixture()->stages[1], 904);

        self::assertSame([[7, 5], [4, 7], [7, 6]], $match->games);
        self::assertSame([2, 1], $match->score, 'A multi-game match scores games won, not points.');
        self::assertSame(21, $match->winnerId);
        self::assertSame(23, $match->loserId);
    }

    public function testItKeepsAForfeitAsAForfeit(): void
    {
        $match = $this->matchWithId($this->normaliseFixture()->stages[0], 702);

        self::assertTrue($match->forfeited);
        self::assertSame([], $match->games);
        self::assertSame([], $match->score);
    }

    /**
     * The two stages of the same bracket use disjoint id spaces — the same
     * blader is a different id in each, with nothing but their name in common.
     * That is why participants are listed per stage and never merged here.
     */
    public function testEachStageCarriesItsOwnEntrantsInSeededOrder(): void
    {
        $snapshot = $this->normaliseFixture();

        $group = array_map(static fn (ChallongeParticipant $p): array => [$p->seed, $p->name], $snapshot->stages[0]->participants);
        $final = array_map(static fn (ChallongeParticipant $p): int => $p->id, $snapshot->stages[1]->participants);

        self::assertSame([[1, 'Obelix'], [2, 'Sanya0207'], [3, 'Guy "The {Bracket}" \o/'], [4, 'giglio15 (invitation pending)']], $group);

        self::assertSame(
            [],
            array_intersect(array_map(static fn (ChallongeParticipant $p): int => $p->id, $snapshot->stages[0]->participants), $final),
        );
    }

    public function testItReadsTheStandingsOfEveryStage(): void
    {
        $snapshot = $this->normaliseFixture();

        self::assertCount(4, $snapshot->stages[0]->standings);
        self::assertCount(4, $snapshot->stages[1]->standings);
        self::assertTrue($snapshot->hasStandings());

        self::assertSame(
            ['played', 'remaining', 'wins', 'losses', 'ties', 'game_wins', 'game_ties', 'byes', 'tie_break_points', 'custom', 'median buchholz', 'match wins vs tied', 'points difference'],
            array_keys($snapshot->stages[0]->standings[0]->columns),
            'The group stage\'s statistics, under the keys Challonge sent them with.',
        );

        self::assertSame([], $snapshot->stages[1]->standings[0]->columns, 'A final-stage table is rank, name and account, and nothing else.');
        self::assertSame(21, $snapshot->stages[1]->standings[0]->participantId);
    }

    /**
     * The top level carries `standings` as well as `module_standings` on a
     * one-stage table bracket. The module's are the ones every snapshot was
     * transcribed from, so a stage with both is read from those.
     */
    public function testTheTopLevelIsRankedByTheModulesStandings(): void
    {
        $snapshot = $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'swiss', 'state' => 'complete'],
            'matches_by_round' => ['1' => [$this->match(1)]],
            'participants' => $this->entrants(),
            'standings' => ['kind' => 'table', 'rows' => [['participant_id' => 12, 'name' => 'Fairy', 'rank' => 1]]],
            'module_standings' => ['kind' => 'table', 'rows' => [['participant_id' => 11, 'name' => 'Obelix', 'rank' => 1]]],
        ]);

        self::assertSame('Obelix', $snapshot->stages[0]->standings[0]->name);
    }

    /**
     * The real 23 August capture against the snapshot the old route made of
     * the same evening: every fact that is the same either way — the rounds,
     * the entrants, every match and game, and who finished where — comes out
     * identical. Only the standings' statistics are in the JSON's words
     * rather than the table's, and the source is the bracket's own address.
     */
    public function testARealCaptureReadsAsTheSnapshotTheOldRouteMade(): void
    {
        $captured = $this->normaliser->normalise(
            capture: ChallongeCapture::fromJson(ChallongeCaptures::bracket(ChallongeCaptures::REAL_SLUG), ChallongeCaptures::groupStage(ChallongeCaptures::REAL_SLUG)),
            url: ChallongeUrl::fromString('https://challonge.com/'.ChallongeCaptures::REAL_SLUG),
            fetchedAt: new \DateTimeImmutable('2026-12-14T12:00:00+00:00'),
        );
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn(dirname(__DIR__, 2));
        $stored = (new ChallongeSnapshotReader(new ChallongeSnapshotFiles($kernel)))->read(ChallongeCaptures::REAL_SLUG);

        self::assertSame('https://challonge.com/vcxocrcg', $captured->sourceUrl);
        self::assertSame($this->facts($stored), $this->facts($captured));
    }

    public function testItKeepsWhereTheBracketCameFrom(): void
    {
        $snapshot = $this->normaliseFixture();

        self::assertSame('fixture1', $snapshot->slug);
        self::assertSame('https://challonge.com/fixture1', $snapshot->sourceUrl);
        self::assertSame(18169778, $snapshot->tournamentId);
        self::assertSame('single elimination', $snapshot->tournamentType);
        self::assertSame('complete', $snapshot->tournamentState);
        self::assertFalse($snapshot->isTeamTournament);
        self::assertSame(7, $snapshot->matchCount(), 'Three Swiss matches, three in the cut, and the playoff.');
    }

    public function testItRefusesAStoreWithNoTournamentInIt(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('carries no tournament id or type');

        $this->normalise(['tournament' => ['state' => 'complete']]);
    }

    /**
     * The store is an undocumented embed payload. A field that changes type is
     * how we would find out it had changed shape, so it has to be loud — a
     * snapshot quietly missing a column is the one outcome worth avoiding.
     */
    public function testItRefusesAFieldThatHasChangedType(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('The Challonge field "raw_identifier" holds int where text was expected. The bracket payload has changed shape.');

        $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'swiss', 'state' => 'complete'],
            'matches_by_round' => ['1' => [['id' => 1, 'round' => 1, 'raw_identifier' => 3]]],
        ]);
    }

    /**
     * Null, on the other hand, is Challonge's ordinary way of saying a bracket
     * had no playoff, or a match no winner yet, or an entrant no account.
     */
    public function testItTakesEveryNullChallongeLegitimatelyWrites(): void
    {
        $snapshot = $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'swiss', 'state' => 'complete', 'is_team' => null],
            'name' => null,
            'third_place_match' => null,
            'matches_by_round' => ['1' => [[
                'id' => 1,
                'round' => 1,
                'state' => 'open',
                'raw_identifier' => 'A',
                'player1' => ['id' => 11, 'seed' => 1, 'display_name' => 'Obelix', 'participant_id' => null],
                'player2' => null,
                'games' => [],
                'scores' => [],
                'winner_id' => null,
                'loser_id' => null,
                'forfeited' => null,
            ]]],
        ]);

        $match = $snapshot->stages[0]->matches[0];

        self::assertNull($match->player2Id);
        self::assertNull($match->winnerId);
        self::assertFalse($match->forfeited);
        self::assertSame([], $match->games);
        self::assertNull($snapshot->stages[0]->name);
        self::assertNull($snapshot->stages[0]->participants[0]->participantId);
    }

    public function testItRefusesAMatchWithNoId(): void
    {
        $this->expectException(ChallongeFetchException::class);
        $this->expectExceptionMessage('carries no id');

        $this->normalise([
            'tournament' => ['id' => 7, 'tournament_type' => 'swiss', 'state' => 'complete'],
            'matches_by_round' => ['1' => [['round' => 1]]],
        ]);
    }

    /**
     * A snapshot with what may differ between the two routes taken out.
     *
     * @return array<string, mixed>
     */
    private function facts(ChallongeSnapshot $snapshot): array
    {
        $facts = $snapshot->toArray();
        unset($facts['source_url'], $facts['fetched_at']);

        foreach ($facts['stages'] as $position => $stage) {
            $facts['stages'][$position]['standings'] = array_map(
                static fn (array $row): array => [$row['rank'], $row['name'], $row['challonge_user'], $row['match_ids']],
                $stage['standings'],
            );
        }

        return $facts;
    }

    /**
     * @return array<string, mixed>
     */
    private function match(int $id): array
    {
        return [
            'id' => $id,
            'round' => 1,
            'raw_identifier' => 'A',
            'state' => 'complete',
            'player1_id' => 11,
            'player2_id' => 12,
            'games' => [[7, 4]],
            'scores' => [7, 4],
            'winner_id' => 11,
            'loser_id' => 12,
        ];
    }

    /**
     * The stage's `participants` map, keyed by id as Challonge keys it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function entrants(): array
    {
        return [
            '11' => ['id' => 11, 'seed' => 1, 'display_name' => 'Obelix'],
            '12' => ['id' => 12, 'seed' => 2, 'display_name' => 'Fairy'],
        ];
    }

    private function matchWithId(ChallongeStage $stage, int $id): ChallongeMatch
    {
        foreach ($stage->matches as $match) {
            if ($id === $match->id) {
                return $match;
            }
        }

        self::fail(sprintf('The stage holds no match %d.', $id));
    }

    private function normaliseFixture(): ChallongeSnapshot
    {
        return $this->normaliser->normalise(
            capture: ChallongeCapture::fromJson(ChallongeCaptures::bracket(), ChallongeCaptures::groupStage()),
            url: ChallongeUrl::fromString('https://challonge.com/fixture1'),
            fetchedAt: new \DateTimeImmutable('2026-08-24T12:00:00+00:00'),
        );
    }

    /**
     * @param array<string, mixed> $bracket
     */
    private function normalise(array $bracket): ChallongeSnapshot
    {
        return $this->normaliser->normalise(
            capture: new ChallongeCapture($bracket, ['groups' => []]),
            url: ChallongeUrl::fromString('https://challonge.com/fixture1'),
            fetchedAt: new \DateTimeImmutable('2026-08-24T12:00:00+00:00'),
        );
    }
}
