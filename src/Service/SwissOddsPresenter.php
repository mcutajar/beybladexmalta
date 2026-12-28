<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ChallongeStageKind;
use App\Entity\Player;
use App\Entity\TournamentParticipant;
use App\Entity\TournamentStage;

/**
 * How often each Swiss place has gone on to win the cut.
 *
 * Counted from finishing positions in the archive. An event takes part when it
 * was one Swiss stage followed by a cut that somebody won: a single-stage
 * event has no cut, a 2v2 evening has no archived stages, and two groups side
 * by side would have two first places.
 *
 * **A place is measured against the cuts it reached, not against every
 * event.** Cuts run from four entrants to sixteen, so ninth has had far fewer
 * chances than first. `advanced` is Challonge's own mark of who went through.
 *
 * @phpstan-type CutWin array{name: string, player: ?Player, held_on: \DateTimeImmutable, event: string, event_id: ?int}
 * @phpstan-type MostOften array{names: list<string>, times: int}
 * @phpstan-type PlaceOdds array{place: int, won: int, reached: int, one_in: ?int, bar: int, best: bool, most: ?MostOften, history: list<CutWin>}
 * @phpstan-type Odds array{events: int, from: ?\DateTimeImmutable, to: ?\DateTimeImmutable, places: list<PlaceOdds>}
 */
final class SwissOddsPresenter
{
    /**
     * How many cuts a place has to reach before it can be the likeliest.
     *
     * Every place that has reached a cut is listed, but few cuts go as deep as
     * sixteenth, and one win out of three there is not a better bet than
     * fourteen out of fifty-four.
     */
    public const MINIMUM_CUTS = 5;

    /**
     * @param list<TournamentStage> $stages every group and cut, oldest event first
     *
     * @return Odds
     */
    public function present(array $stages): array
    {
        /** @var array<int, int> $reached */
        $reached = [];
        /** @var array<int, list<CutWin>> $wins newest first, by Swiss place */
        $wins = [];
        $events = 0;
        $from = null;
        $to = null;

        foreach ($this->events($stages) as [$swiss, $cut]) {
            $winner = $this->winnerOf($cut);
            $entry = null === $winner ? null : $this->swissEntryOf($winner, $swiss);
            if (null === $winner || null === $entry) {
                continue;
            }

            $heldOn = $swiss->getTournament()->getHeldOn();
            ++$events;
            $from ??= $heldOn;
            $to = $heldOn;

            foreach ($this->qualifiers($swiss) as $qualifier) {
                $place = (int) $qualifier->getStageRank();
                $reached[$place] = ($reached[$place] ?? 0) + 1;
            }

            $place = (int) $entry->getStageRank();
            $wins[$place] ??= [];
            array_unshift($wins[$place], [
                'name' => $winner->getPlayer()?->getName() ?? $this->plainName($winner),
                'player' => $winner->getPlayer(),
                'held_on' => $heldOn,
                'event' => $swiss->getTournament()->getTitle(),
                'event_id' => $swiss->getTournament()->getId(),
            ]);
        }

        ksort($reached);

        $rates = [];
        foreach ($reached as $place => $cuts) {
            $rates[$place] = count($wins[$place] ?? []) / $cuts;
        }

        // A young archive has no settled place yet, and then all of them stand.
        $settled = array_filter($rates, static fn (int $place): bool => $reached[$place] >= self::MINIMUM_CUTS, ARRAY_FILTER_USE_KEY);
        $contenders = [] === $settled ? $rates : $settled;
        $best = [] === $contenders ? 0.0 : max($contenders);
        $places = [];

        foreach ($rates as $place => $rate) {
            $places[] = [
                'place' => $place,
                'won' => count($wins[$place] ?? []),
                'reached' => $reached[$place],
                'one_in' => $rate > 0 ? (int) round(1 / $rate) : null,
                'bar' => $best > 0 ? min(100, (int) round($rate / $best * 100)) : 0,
                'best' => $rate > 0 && $rate === $best && isset($contenders[$place]),
                'most' => $this->mostOften($wins[$place] ?? []),
                'history' => $wins[$place] ?? [],
            ];
        }

        return ['events' => $events, 'from' => $from, 'to' => $to, 'places' => $places];
    }

    /**
     * Whoever has won most often from one place, ties included.
     *
     * @param list<CutWin> $wins
     *
     * @return ?MostOften
     */
    private function mostOften(array $wins): ?array
    {
        if ([] === $wins) {
            return null;
        }

        $tally = array_count_values(array_column($wins, 'name'));
        $times = max($tally);
        $names = array_map(strval(...), array_keys($tally, $times, true));
        sort($names);

        return ['names' => $names, 'times' => $times];
    }

    /**
     * The Swiss stage and the cut of every event that has exactly one of each.
     *
     * @param list<TournamentStage> $stages
     *
     * @return list<array{TournamentStage, TournamentStage}>
     */
    private function events(array $stages): array
    {
        /** @var array<int, array{groups: list<TournamentStage>, cuts: list<TournamentStage>}> $byEvent */
        $byEvent = [];

        foreach ($stages as $stage) {
            $event = spl_object_id($stage->getTournament());
            $byEvent[$event] ??= ['groups' => [], 'cuts' => []];

            if (ChallongeStageKind::Group === $stage->getKind()) {
                $byEvent[$event]['groups'][] = $stage;
            } elseif (ChallongeStageKind::Final === $stage->getKind()) {
                $byEvent[$event]['cuts'][] = $stage;
            }
        }

        $events = [];
        foreach ($byEvent as ['groups' => $groups, 'cuts' => $cuts]) {
            if (1 === count($groups) && 1 === count($cuts) && 'swiss' === $groups[0]->getFormat()) {
                $events[] = [$groups[0], $cuts[0]];
            }
        }

        return $events;
    }

    private function winnerOf(TournamentStage $cut): ?TournamentParticipant
    {
        foreach ($cut->getParticipants() as $participant) {
            if (1 === $participant->getStageRank()) {
                return $participant;
            }
        }

        return null;
    }

    /**
     * The cut's winner as they were entered in the Swiss.
     *
     * The two stages number their entrants separately, so the blader is what
     * joins them. The bracket's own spelling is tried first because two
     * entrants of one event can be filed under a single blader, and then only
     * the name says which of them won.
     */
    private function swissEntryOf(TournamentParticipant $winner, TournamentStage $swiss): ?TournamentParticipant
    {
        $qualifiers = $this->qualifiers($swiss);

        foreach ($qualifiers as $qualifier) {
            if ($this->plainName($qualifier) === $this->plainName($winner)) {
                return $qualifier;
            }
        }

        foreach ($qualifiers as $qualifier) {
            if (null !== $winner->getPlayer() && $qualifier->getPlayer() === $winner->getPlayer()) {
                return $qualifier;
            }
        }

        return null;
    }

    /**
     * @return list<TournamentParticipant>
     */
    private function qualifiers(TournamentStage $swiss): array
    {
        return array_values(array_filter(
            $swiss->getParticipants()->toArray(),
            static fn (TournamentParticipant $participant): bool => $participant->hasAdvanced() && null !== $participant->getStageRank(),
        ));
    }

    private function plainName(TournamentParticipant $participant): string
    {
        return str_replace(' (invitation pending)', '', $participant->getName());
    }
}
