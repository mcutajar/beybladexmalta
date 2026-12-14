<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ChallongeCapture;
use App\Dto\ChallongeMatch;
use App\Dto\ChallongeParticipant;
use App\Dto\ChallongeRound;
use App\Dto\ChallongeSnapshot;
use App\Dto\ChallongeStage;
use App\Dto\ChallongeStageKind;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;

/**
 * Flattens a browser capture of a bracket into the snapshot we keep.
 *
 * Challonge splits a bracket across the capture's two documents. A Swiss event
 * with a top cut puts the Swiss rounds in `group_stage.json`'s `groups[0]` and
 * the cut at the top of `bracket.json`; a Swiss-only or round-robin event puts
 * everything in `bracket.json` and has no groups at all. Here both become a
 * list of stages in the order they were played, and everything that is only
 * there for the page — portrait URLs, checksums, chat and station flags, and
 * the fields that are null in every match of every bracket — is left behind.
 *
 * The documents are the `/module` page's old tournament store under a new
 * address, and the snapshot they produce is the same one: the corpus of
 * captured brackets was re-read through this route when it was introduced and
 * every match, entrant, round and rank came out as it had been stored. What
 * differs is that a match names its players by id and the players sit in one
 * `participants` map, and that the standings arrive as JSON rather than as a
 * rendered table (see ChallongeStandingsReader).
 */
class ChallongeStoreNormaliser
{
    private readonly ChallongeFields $fields;

    public function __construct(
        private ChallongeStandingsReader $standingsReader,
    ) {
        /*
         * Nothing in the store is guaranteed, so every read out of it goes
         * through this. What counts as ordinary and what counts as the payload
         * having changed shape is spelled out on ChallongeFields.
         */
        $this->fields = new ChallongeFields(
            'Challonge field',
            static fn (string $problem): \Throwable => new ChallongeFetchException($problem.' The bracket payload has changed shape.'),
        );
    }

    public function normalise(
        ChallongeCapture $capture,
        ChallongeUrl $url,
        \DateTimeImmutable $fetchedAt,
    ): ChallongeSnapshot {
        $store = $capture->bracket;
        $tournament = $this->fields->arrayAt($store, 'tournament');

        $id = $this->fields->intAt($tournament, 'id');
        $type = $this->fields->nonEmptyStringAt($tournament, 'tournament_type');

        if (null === $id || null === $type) {
            throw new ChallongeFetchException('The tournament store carries no tournament id or type.');
        }

        $groups = $this->fields->arrayListAt($capture->groupStage, 'groups');

        $stages = [];

        foreach ($groups as $group) {
            $stages[] = $this->stage(
                collection: $group,
                kind: ChallongeStageKind::Group,
                fallbackFormat: $type,
                standings: $this->fields->arrayAt($group, 'standings'),
            );
        }

        /*
         * The top level carries `module_standings` — the table the old module
         * page rendered into its body — and, for a Swiss or round-robin
         * bracket, `standings` as well, which hold the same rows. The module's
         * are the ones every snapshot so far was transcribed from, and the
         * only ones an elimination stage has.
         */
        $stages[] = $this->stage(
            collection: $store,
            kind: [] === $groups ? ChallongeStageKind::Single : ChallongeStageKind::Final,
            fallbackFormat: $type,
            standings: $this->fields->arrayAt($store, 'module_standings'),
        );

        return new ChallongeSnapshot(
            slug: $url->slug,
            sourceUrl: $url->bracketUrl(),
            fetchedAt: $fetchedAt,
            tournamentId: $id,
            tournamentType: $type,
            tournamentState: $this->fields->nonEmptyStringAt($tournament, 'state') ?? 'unknown',
            isTeamTournament: true === ($tournament['is_team'] ?? null),
            stages: $stages,
        );
    }

    /**
     * @param array<string, mixed> $collection either `bracket.json` itself or one of its groups
     * @param array<string, mixed> $standings  the stage's standings object, empty when it has none
     */
    private function stage(
        array $collection,
        ChallongeStageKind $kind,
        string $fallbackFormat,
        array $standings,
    ): ChallongeStage {
        $rawMatches = $this->rawMatches($collection);
        $entrants = $this->fields->arrayAt($collection, 'participants');

        return new ChallongeStage(
            kind: $kind,
            name: $this->fields->nonEmptyStringAt($collection, 'name'),
            format: $this->fields->nonEmptyStringAt($this->fields->arrayAt($collection, 'tournament'), 'tournament_type') ?? $fallbackFormat,
            rounds: $this->rounds($collection),
            participants: $this->participants($rawMatches, $entrants),
            matches: $this->matches($rawMatches, $entrants),
            standings: $this->standingsReader->read($standings),
        );
    }

    /**
     * @param array<string, mixed> $collection
     *
     * @return list<ChallongeRound>
     */
    private function rounds(array $collection): array
    {
        $rounds = [];

        foreach ($this->fields->arrayListAt($collection, 'rounds') as $round) {
            $number = $this->fields->intAt($round, 'number');

            if (null !== $number) {
                $rounds[] = new ChallongeRound($number, $this->fields->nonEmptyStringAt($round, 'title'));
            }
        }

        return $rounds;
    }

    /**
     * Every match the stage holds, in the order it was played.
     *
     * The third-place playoff is not in `matches_by_round` — it hangs off the
     * store on its own, and would simply go missing if it were not picked up
     * here. It is flagged rather than merged in silently, because "the last
     * match of the final stage" is how the knockout winner is identified and
     * the playoff is played after it.
     *
     * @param array<string, mixed> $collection
     *
     * @return list<array{array<string, mixed>, bool}> each raw match, with whether it is a consolation match
     */
    private function rawMatches(array $collection): array
    {
        $matches = [];
        $seen = [];

        $byRound = $this->fields->arrayAt($collection, 'matches_by_round');
        ksort($byRound, \SORT_NUMERIC);

        foreach ($byRound as $round) {
            foreach ($this->fields->arrayListIn($round, 'matches_by_round') as $match) {
                $matches[] = [$match, false];

                $id = $this->fields->intAt($match, 'id');

                if (null !== $id) {
                    $seen[$id] = true;
                }
            }
        }

        $consolation = $this->fields->arrayListAt($collection, 'consolation_matches');

        $thirdPlace = $collection['third_place_match'] ?? null;

        if (is_array($thirdPlace)) {
            $consolation[] = $thirdPlace;
        }

        foreach ($consolation as $match) {
            $id = $this->fields->intAt($match, 'id');

            if (null === $id || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $matches[] = [$match, true];
        }

        return $matches;
    }

    /**
     * @param list<array{array<string, mixed>, bool}> $rawMatches
     * @param array<array-key, mixed>                 $entrants   the stage's `participants` map, keyed by id
     *
     * @return list<ChallongeMatch>
     */
    private function matches(array $rawMatches, array $entrants): array
    {
        return array_map(
            fn (array $raw): ChallongeMatch => $this->match($raw[0], $entrants, consolation: $raw[1]),
            $rawMatches,
        );
    }

    /**
     * @param array<string, mixed>    $match
     * @param array<array-key, mixed> $entrants
     */
    private function match(array $match, array $entrants, bool $consolation): ChallongeMatch
    {
        $id = $this->fields->intAt($match, 'id');

        if (null === $id) {
            throw new ChallongeFetchException('A match in the tournament store carries no id.');
        }

        return new ChallongeMatch(
            id: $id,
            round: $this->fields->intAt($match, 'round') ?? 0,
            identifier: $this->fields->nonEmptyStringAt($match, 'raw_identifier'),
            state: $this->fields->nonEmptyStringAt($match, 'state') ?? 'unknown',
            player1Id: $this->fields->intAt($this->player($match, 'player1', $entrants), 'id'),
            player2Id: $this->fields->intAt($this->player($match, 'player2', $entrants), 'id'),
            games: $this->games($match),
            score: $this->fields->integersIn($this->fields->arrayAt($match, 'scores'), 'scores'),
            winnerId: $this->fields->intAt($match, 'winner_id'),
            loserId: $this->fields->intAt($match, 'loser_id'),
            forfeited: true === ($match['forfeited'] ?? null),
            consolation: $consolation,
        );
    }

    /**
     * @param array<string, mixed> $match
     *
     * @return list<list<int>>
     */
    private function games(array $match): array
    {
        $games = [];

        foreach ($this->fields->arrayListAt($match, 'games') as $game) {
            $games[] = $this->fields->integersIn($game, 'games');
        }

        return $games;
    }

    /**
     * Every entrant this stage saw play, in seeded order. They are kept per
     * stage because the group and final stages use disjoint id spaces.
     *
     * Collected from the matches rather than copied from the `participants`
     * map, which is what the snapshot has always held: an entrant who never
     * played a match is not in the bracket's record of who played whom.
     *
     * @param list<array{array<string, mixed>, bool}> $rawMatches
     * @param array<array-key, mixed>                 $entrants   the stage's `participants` map, keyed by id
     *
     * @return list<ChallongeParticipant>
     */
    private function participants(array $rawMatches, array $entrants): array
    {
        $participants = [];

        foreach ($rawMatches as [$match]) {
            foreach (['player1', 'player2'] as $side) {
                $player = $this->player($match, $side, $entrants);

                $id = $this->fields->intAt($player, 'id');
                $name = $this->fields->nonEmptyStringAt($player, 'display_name');

                if (null === $id || null === $name || isset($participants[$id])) {
                    continue;
                }

                $participants[$id] = new ChallongeParticipant(
                    id: $id,
                    participantId: $this->fields->intAt($player, 'participant_id'),
                    seed: $this->fields->intAt($player, 'seed'),
                    name: $name,
                );
            }
        }

        $participants = array_values($participants);

        usort(
            $participants,
            static fn (ChallongeParticipant $a, ChallongeParticipant $b): int => ($a->seed ?? \PHP_INT_MAX) <=> ($b->seed ?? \PHP_INT_MAX),
        );

        return $participants;
    }

    /**
     * One side of a match, whole.
     *
     * A match in `matches_by_round` names its players by id (`player1_id`)
     * and the stage lists them once in `participants`; the third-place
     * playoff and the consolation matches still carry the player object
     * itself. Both are read here, so nothing below has to know which a match
     * was. An id the map does not hold is kept as a bare id rather than
     * dropped, so the match still says who played in it.
     *
     * @param array<string, mixed>    $match
     * @param array<array-key, mixed> $entrants
     *
     * @return array<string, mixed>
     */
    private function player(array $match, string $side, array $entrants): array
    {
        $embedded = $this->fields->arrayAt($match, $side);

        if ([] !== $embedded) {
            return $embedded;
        }

        $id = $this->fields->intAt($match, $side.'_id');

        if (null === $id) {
            return [];
        }

        $entrant = $entrants[$id] ?? null;

        if (null === $entrant) {
            return ['id' => $id];
        }

        if (!is_array($entrant)) {
            throw $this->fields->refuse(sprintf('The participant %d is %s rather than an object.', $id, get_debug_type($entrant)));
        }

        return $entrant;
    }
}
