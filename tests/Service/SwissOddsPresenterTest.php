<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Dto\ChallongeRecord;
use App\Dto\ChallongeStageKind;
use App\Entity\Player;
use App\Entity\Tournament;
use App\Entity\TournamentParticipant;
use App\Entity\TournamentStage;
use App\Service\SwissOddsPresenter;
use PHPUnit\Framework\TestCase;

/**
 * The Swiss odds, on events built to have one shape each.
 */
final class SwissOddsPresenterTest extends TestCase
{
    private int $nextEntrant = 1;

    /** @var list<TournamentStage> */
    private array $stages = [];

    public function testAPlaceIsMeasuredAgainstTheCutsItReached(): void
    {
        $this->event('2026-01-01', ['A', 'B', 'C', 'D'], cut: 2, winner: 'B');
        $this->event('2026-01-02', ['A', 'B', 'C', 'D'], cut: 4, winner: 'C');
        $this->event('2026-01-03', ['A', 'B', 'C', 'D'], cut: 4, winner: 'B');

        $second = $this->place(2);
        self::assertSame([2, 3], [$second['won'], $second['reached']]);

        $third = $this->place(3);
        self::assertSame([1, 2, 2], [$third['won'], $third['reached'], $third['one_in']]);
    }

    public function testBarsAreMeasuredAgainstTheLikeliestPlace(): void
    {
        $this->event('2026-01-01', ['A', 'B'], cut: 2, winner: 'A');
        $this->event('2026-01-02', ['A', 'B'], cut: 2, winner: 'B');
        $this->event('2026-01-03', ['A', 'B'], cut: 2, winner: 'B');

        self::assertSame([50, false], [$this->place(1)['bar'], $this->place(1)['best']]);
        self::assertSame([100, true], [$this->place(2)['bar'], $this->place(2)['best']]);
    }

    public function testTheHistoryHoldsEveryWinNewestFirst(): void
    {
        $this->event('2026-01-01', ['A', 'B'], cut: 2, winner: 'A');
        $this->event('2026-01-02', ['C', 'B'], cut: 2, winner: 'C');
        $this->event('2026-01-03', ['A', 'B'], cut: 2, winner: 'B');

        $history = $this->place(1)['history'];

        self::assertSame(['C', 'A'], array_column($history, 'name'));
        self::assertSame('Event of 2026-01-02', $history[0]['event']);
        self::assertSame('2026-01-02', $history[0]['held_on']->format('Y-m-d'));
    }

    public function testMostOftenNamesWhoeverHasWonMostFromThatPlace(): void
    {
        $this->event('2026-01-01', ['A', 'B'], cut: 2, winner: 'A');
        $this->event('2026-01-02', ['C', 'A'], cut: 2, winner: 'C');
        $this->event('2026-01-03', ['A', 'B'], cut: 2, winner: 'A');
        // Won from second, so it says nothing about first.
        $this->event('2026-01-04', ['B', 'C'], cut: 2, winner: 'C');

        self::assertSame(['names' => ['A'], 'times' => 2], $this->place(1)['most']);
    }

    public function testATieForMostOftenNamesEverybodyInIt(): void
    {
        $this->event('2026-01-01', ['C', 'B'], cut: 2, winner: 'C');
        $this->event('2026-01-02', ['A', 'B'], cut: 2, winner: 'A');

        self::assertSame(['names' => ['A', 'C'], 'times' => 1], $this->place(1)['most']);
    }

    public function testEveryPlaceThatReachedACutIsListedEvenWinless(): void
    {
        $this->event('2026-01-01', array_map(strval(...), range(101, 134)), cut: 16, winner: '104');

        self::assertSame(range(1, 16), array_column($this->odds()['places'], 'place'));
        self::assertNull($this->place(16)['one_in']);
        self::assertNull($this->place(16)['most']);
        self::assertSame([], $this->place(16)['history']);
    }

    /**
     * Sixteenth reaches very few cuts, so one win from there is a rate nobody
     * should bet on.
     */
    public function testAPlaceThatRarelyReachesTheCutIsNeverTheLikeliest(): void
    {
        for ($day = 1; $day <= SwissOddsPresenter::MINIMUM_CUTS; ++$day) {
            $this->event('2026-01-0'.$day, ['A', 'B', 'C'], cut: 2, winner: $day < 3 ? 'A' : 'B');
        }
        $this->event('2026-01-09', ['A', 'B', 'C'], cut: 3, winner: 'C');

        self::assertSame([1, 1, false, 100], [
            $this->place(3)['won'],
            $this->place(3)['one_in'],
            $this->place(3)['best'],
            $this->place(3)['bar'],
        ]);
        self::assertTrue($this->place(2)['best']);
    }

    /**
     * It happens: `bob` and `bob jr` both entered one evening and are filed
     * under the same blader.
     */
    public function testTwoEntrantsFiledUnderOneBladerAreToldApartByName(): void
    {
        $bob = $this->blader('BOB');
        $this->event('2026-01-01', ['bob', 'A', 'bob jr'], cut: 3, winner: 'bob jr', bladers: ['bob' => $bob, 'bob jr' => $bob]);

        self::assertSame([0, 0, 1], array_column($this->odds()['places'], 'won'));
        self::assertSame('BOB', $this->place(3)['history'][0]['name']);
    }

    public function testAWinnerSpeltDifferentlyInTheCutIsFoundThroughTheBlader(): void
    {
        $sanya = $this->blader('Sanya');
        $this->event('2026-01-01', ['A', 'Sanya0207'], cut: 2, winner: 'sAnJa (invitation pending)', bladers: [
            'Sanya0207' => $sanya,
            'sAnJa (invitation pending)' => $sanya,
        ]);

        self::assertSame(1, $this->place(2)['won']);
    }

    public function testAnEventWithoutACutOrAWinnerIsNotCounted(): void
    {
        $this->event('2026-01-01', ['A', 'B'], cut: 2, winner: null);
        array_pop($this->stages);
        $this->event('2026-01-02', ['A', 'B'], cut: 2, winner: null);

        self::assertSame(['events' => 0, 'from' => null, 'to' => null, 'places' => []], $this->odds());
    }

    /**
     * @param list<string>          $swiss   entrants in finishing order
     * @param array<string, Player> $bladers who an entrant turned out to be, by bracket spelling
     */
    private function event(string $heldOn, array $swiss, int $cut, ?string $winner, array $bladers = []): void
    {
        $tournament = new Tournament();
        $tournament->setTitle('Event of '.$heldOn);
        $tournament->setHeldOn(new \DateTimeImmutable($heldOn));

        $group = new TournamentStage($tournament, 0, ChallongeStageKind::Group);
        $group->transcribe(ChallongeStageKind::Group, null, 'swiss', 5);

        foreach ($swiss as $index => $name) {
            $this->entrant($group, $name, $index + 1, $index < $cut, $bladers[$name] ?? null);
        }

        $final = new TournamentStage($tournament, 1, ChallongeStageKind::Final);
        if (null !== $winner) {
            $this->entrant($final, $winner, 1, false, $bladers[$winner] ?? null);
        }

        array_push($this->stages, $group, $final);
    }

    private function entrant(TournamentStage $stage, string $name, int $rank, bool $advanced, ?Player $blader): void
    {
        $entrant = new TournamentParticipant($stage, $this->nextEntrant++, $name);
        $entrant->transcribe($name, null, null, $rank, $advanced, ChallongeRecord::nothing());
        $entrant->isBlader($blader);
    }

    private function blader(string $name): Player
    {
        $player = new Player();
        $player->setName($name);

        return $player;
    }

    /**
     * @return array{events: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, places: list<array{place: int, won: int, reached: int, one_in: ?int, bar: int, best: bool, most: ?array{names: list<string>, times: int}, history: list<array{name: string, player: ?Player, held_on: \DateTimeImmutable, event: string, event_id: ?int}>}>}
     */
    private function odds(): array
    {
        return (new SwissOddsPresenter())->present($this->stages);
    }

    /**
     * @return array{place: int, won: int, reached: int, one_in: ?int, bar: int, best: bool, most: ?array{names: list<string>, times: int}, history: list<array{name: string, player: ?Player, held_on: \DateTimeImmutable, event: string, event_id: ?int}>}
     */
    private function place(int $place): array
    {
        foreach ($this->odds()['places'] as $odds) {
            if ($odds['place'] === $place) {
                return $odds;
            }
        }

        self::fail(sprintf('Place %d is not listed.', $place));
    }
}
