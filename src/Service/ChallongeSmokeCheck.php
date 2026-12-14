<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ChallongeCapture;
use App\Dto\ChallongeSmokeFinding;
use App\Dto\ChallongeSmokeReport;
use App\Exception\ChallongeFetchException;

/**
 * Asks a browser capture of a Challonge bracket whether it is still the shape
 * this app reads.
 *
 * The two documents a capture holds are what Challonge's own bracket page
 * loads, not a documented API, and Challonge owes nobody notice before
 * changing them — it rebuilt the page they replaced without any. Managing that
 * means finding out at the top of an import rather than at row 40 on a
 * Saturday night, so ChallongeCaptureReader runs this before anything is
 * parsed or written.
 *
 * So this is a checklist rather than a parse. It reports every expectation,
 * held or not, because on the day something does change the passes either side
 * of the failure are what say how much of the capture is still the shape we
 * knew.
 *
 * Two of the expectations are prerequisites — there is no reading a tournament
 * out of a document that is not JSON — and everything after them is
 * independent, so one broken field does not hide the next.
 *
 * What it deliberately does not assert is that the bracket has been *played*.
 * A cut that has not started yet, or a match nobody has won, is an ordinary
 * state of a live bracket and not a change in shape. Everything checked here
 * is checked on the stage that orders the event, which is the stage an import
 * cannot do without.
 */
class ChallongeSmokeCheck
{
    private const BRACKET = 'a bracket.json that decodes as a JSON object';

    private const GROUP_STAGE = 'a group_stage.json that decodes as a JSON object listing its groups';

    private const TOURNAMENT = 'a tournament with an id and a format';

    private const ROUNDS = 'at least one round';

    private const MATCHES = 'at least one match';

    private const MATCH_SHAPE = 'matches carrying an id, two named entrants, the scores and a winner';

    private const STANDINGS = 'standings for the stage that orders the event';

    /**
     * In the order they are looked for, so a report can list the ones it never
     * reached rather than dropping them.
     */
    private const EXPECTATIONS = [
        self::BRACKET,
        self::GROUP_STAGE,
        self::TOURNAMENT,
        self::ROUNDS,
        self::MATCHES,
        self::MATCH_SHAPE,
        self::STANDINGS,
    ];

    /**
     * The fields an import reads out of every match, whichever way it names
     * its players. `id` earns its place here rather than in the message
     * alone: ChallongeStoreNormaliser throws outright on a match without one,
     * which is the bare parse error this whole check exists to arrive ahead of.
     */
    private const MATCH_FIELDS = ['id', 'scores', 'winner_id'];

    private const PLAYERS = ['player1', 'player2'];

    /**
     * @param string $source which bracket this is, for the message an abort is made of
     */
    public function check(string $bracketJson, string $groupStageJson, string $source): ChallongeSmokeReport
    {
        try {
            $bracket = ChallongeCapture::decode($bracketJson, ChallongeCapture::BRACKET);
        } catch (ChallongeFetchException $exception) {
            return ChallongeSmokeReport::stoppedAfter($source, [
                ChallongeSmokeFinding::failed(self::BRACKET, 'that '.$exception->getMessage()),
            ], self::EXPECTATIONS);
        }

        $read = ChallongeSmokeFinding::passed(self::BRACKET, sprintf('%d KB carrying %s.', (int) ceil(strlen($bracketJson) / 1024), implode(', ', array_keys($bracket))));

        try {
            $groupStage = ChallongeCapture::decode($groupStageJson, ChallongeCapture::GROUP_STAGE);
        } catch (ChallongeFetchException $exception) {
            return ChallongeSmokeReport::stoppedAfter($source, [
                $read,
                ChallongeSmokeFinding::failed(self::GROUP_STAGE, 'that '.$exception->getMessage()),
            ], self::EXPECTATIONS);
        }

        $groups = $groupStage['groups'] ?? null;

        if (!is_array($groups) || !array_is_list($groups)) {
            return ChallongeSmokeReport::stoppedAfter($source, [
                $read,
                ChallongeSmokeFinding::failed(self::GROUP_STAGE, sprintf('a document whose "groups" is %s; it holds %s.', get_debug_type($groups), implode(', ', array_keys($groupStage)))),
            ], self::EXPECTATIONS);
        }

        $collections = $this->collections($bracket, $groups);

        return new ChallongeSmokeReport($source, [
            $read,
            ChallongeSmokeFinding::passed(self::GROUP_STAGE, [] === $groups ? 'no group stage.' : sprintf('%d %s.', count($groups), 1 === count($groups) ? 'group' : 'groups')),
            $this->tournament($bracket),
            $this->rounds($collections[0]),
            $this->matches($collections[0]),
            $this->matchShape($collections),
            $this->standings($collections[0]),
        ]);
    }

    /**
     * @param array<string, mixed> $bracket
     */
    private function tournament(array $bracket): ChallongeSmokeFinding
    {
        $tournament = $bracket['tournament'] ?? null;

        if (!is_array($tournament)) {
            return ChallongeSmokeFinding::failed(self::TOURNAMENT, sprintf('a bracket whose "tournament" is %s.', get_debug_type($tournament)));
        }

        $id = $tournament['id'] ?? null;

        if (!is_int($id)) {
            return ChallongeSmokeFinding::failed(self::TOURNAMENT, sprintf('a tournament whose "id" is %s.', get_debug_type($id)));
        }

        $type = $tournament['tournament_type'] ?? null;

        if (!is_string($type) || '' === $type) {
            return ChallongeSmokeFinding::failed(self::TOURNAMENT, sprintf(
                'a tournament whose "tournament_type" is %s.',
                '' === $type ? 'empty' : get_debug_type($type),
            ));
        }

        $state = $tournament['state'] ?? null;

        /*
         * The field, named as the field. On a Swiss bracket with a cut
         * `tournament_type` is the *cut's* format, and the row below this one
         * is about the Swiss stage — so this must not read as a description of
         * the event, which is a different scope entirely.
         */
        return ChallongeSmokeFinding::passed(self::TOURNAMENT, sprintf(
            'tournament %d, %s, with tournament_type "%s".',
            $id,
            is_string($state) && '' !== $state ? $state : 'in an unstated state',
            $type,
        ));
    }

    /**
     * @param array{string, array<string, mixed>, array<string, mixed>|null} $stage
     */
    private function rounds(array $stage): ChallongeSmokeFinding
    {
        [$label, $collection] = $stage;

        $rounds = $collection['rounds'] ?? null;

        if (!is_array($rounds)) {
            return ChallongeSmokeFinding::failed(self::ROUNDS, sprintf('%s, whose "rounds" is %s.', $label, get_debug_type($rounds)));
        }

        if ([] === $rounds) {
            return ChallongeSmokeFinding::failed(self::ROUNDS, sprintf('%s, whose "rounds" is empty.', $label));
        }

        return ChallongeSmokeFinding::passed(self::ROUNDS, sprintf('%d in %s.', count($rounds), $label));
    }

    /**
     * @param array{string, array<string, mixed>, array<string, mixed>|null} $stage
     */
    private function matches(array $stage): ChallongeSmokeFinding
    {
        [$label, $collection] = $stage;

        $byRound = $collection['matches_by_round'] ?? null;

        if (!is_array($byRound)) {
            return ChallongeSmokeFinding::failed(self::MATCHES, sprintf('%s, whose "matches_by_round" is %s.', $label, get_debug_type($byRound)));
        }

        $played = 0;

        foreach ($this->onlyArrays($byRound) as $round) {
            $played += count($this->onlyArrays($round));
        }

        if (0 === $played) {
            return ChallongeSmokeFinding::failed(self::MATCHES, sprintf('%s, whose "matches_by_round" holds no matches.', $label));
        }

        return ChallongeSmokeFinding::passed(self::MATCHES, sprintf('%d across %d rounds of %s.', $played, count($byRound), $label));
    }

    /**
     * The fields an import reads out of a match, and the identities it builds
     * its entrant list from.
     *
     * Mostly this checks presence and type rather than content, because
     * Challonge writes null into an ordinary bracket all the time — a slot
     * nobody has reached yet, a match nobody has won — and a rename is what
     * this is looking for. The exception is the players, which are checked for
     * being *whole*: an entrant is an id and a name together, and half an
     * identity costs an entrant and says nothing.
     *
     * @param non-empty-list<array{string, array<string, mixed>, array<string, mixed>|null}> $collections
     */
    private function matchShape(array $collections): ChallongeSmokeFinding
    {
        $decided = 0;
        $contested = 0;
        $seen = 0;

        foreach ($collections as [, $collection]) {
            $entrants = $collection['participants'] ?? [];

            if (!is_array($entrants)) {
                return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf('a stage whose "participants" is %s.', get_debug_type($entrants)));
            }

            foreach ($this->everyMatch($collection) as $position => $match) {
                ++$seen;
                $where = $this->whichMatch($match, $position);

                foreach (self::MATCH_FIELDS as $field) {
                    if (!array_key_exists($field, $match)) {
                        return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf(
                            '%s carrying no "%s" field; it holds %s.',
                            $where,
                            $field,
                            implode(', ', array_keys($match)),
                        ));
                    }
                }

                if (!is_int($match['id'])) {
                    return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf('%s, whose "id" is %s.', $where, get_debug_type($match['id'])));
                }

                $named = 0;

                foreach (self::PLAYERS as $side) {
                    [$player, $problem] = $this->player($match, $side, $entrants, $where);

                    if (null !== $problem) {
                        return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, $problem);
                    }

                    $named += null === $player ? 0 : 1;
                }

                $contested += 2 === $named ? 1 : 0;

                $winner = $match['winner_id'];
                $scores = $match['scores'];

                if (null !== $winner && !is_int($winner)) {
                    return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf('%s, whose "winner_id" is %s.', $where, get_debug_type($winner)));
                }

                if (null !== $scores && !is_array($scores)) {
                    return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf('%s, whose "scores" is %s.', $where, get_debug_type($scores)));
                }

                if (is_int($winner) && is_array($scores) && [] !== $scores) {
                    ++$decided;
                }
            }
        }

        if (0 === $seen) {
            return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, 'a capture with no match anywhere in it to read.');
        }

        /*
         * Every slot being empty is the shape a wholesale rename takes when it
         * happens to stay self-consistent, and a bracket where nobody plays
         * anybody is not a bracket.
         */
        if (0 === $contested) {
            return ChallongeSmokeFinding::failed(self::MATCH_SHAPE, sprintf(
                '%d matches, not one of which names two entrants.',
                $seen,
            ));
        }

        return ChallongeSmokeFinding::passed(self::MATCH_SHAPE, sprintf(
            '%d matches: %d name two entrants, %d carry a winner and a scoreline.',
            $seen,
            $contested,
            $decided,
        ));
    }

    /**
     * One side of a match: either an empty slot, or an entrant with both
     * halves of an identity.
     *
     * A match in `matches_by_round` names its player by id and the stage's
     * `participants` map holds the rest; the third-place playoff still carries
     * the player object itself. An id the map does not hold, or an entrant
     * with an id and no name, is the shape a renamed field takes — and it is
     * the expensive one: the entrant is skipped, the stage ends up with fewer
     * participants than it had, and nothing raises a word.
     *
     * @param array<string, mixed> $match
     * @param array<mixed>         $entrants
     *
     * @return array{?array<string, mixed>, ?string} the entrant, or null for an empty slot; and what is wrong, if anything
     */
    private function player(array $match, string $side, array $entrants, string $where): array
    {
        $player = $match[$side] ?? null;

        if (null === $player || [] === $player) {
            $id = $match[$side.'_id'] ?? null;

            if (null === $id) {
                return [null, null];
            }

            if (!is_int($id)) {
                return [null, sprintf('%s, whose "%s_id" is %s.', $where, $side, get_debug_type($id))];
            }

            $player = $entrants[(string) $id] ?? null;

            if (!is_array($player)) {
                return [null, sprintf('%s, whose %s (%d) is not in the stage\'s "participants".', $where, $side, $id)];
            }
        }

        if (!is_array($player)) {
            return [null, sprintf('%s, whose "%s" is %s.', $where, $side, get_debug_type($player))];
        }

        $id = $player['id'] ?? null;
        $name = $player['display_name'] ?? null;

        if (!is_int($id)) {
            return [null, sprintf(
                '%s, whose %s is named %s but carries no numeric "id"; it holds %s.',
                $where,
                $side,
                is_string($name) ? sprintf('"%s"', $name) : get_debug_type($name),
                implode(', ', array_keys($player)),
            )];
        }

        if (!is_string($name) || '' === $name) {
            return [null, sprintf(
                '%s, whose %s (%d) carries no "display_name"; it holds %s.',
                $where,
                $side,
                $id,
                implode(', ', array_keys($player)),
            )];
        }

        return [$player, null];
    }

    /**
     * @param array<string, mixed> $match
     */
    private function whichMatch(array $match, int $position): string
    {
        $id = $match['id'] ?? null;

        return is_int($id) ? sprintf('match %d', $id) : sprintf('match number %d in the capture', $position + 1);
    }

    /**
     * @param array{string, array<string, mixed>, array<string, mixed>|null} $stage
     */
    private function standings(array $stage): ChallongeSmokeFinding
    {
        [$label, , $standings] = $stage;

        if (null === $standings) {
            return ChallongeSmokeFinding::failed(self::STANDINGS, sprintf(
                '%s with no standings at all. A bracket that states no finishing order cannot be ranked.',
                $label,
            ));
        }

        $rows = $standings['rows'] ?? null;

        if (!is_array($rows) || !array_is_list($rows)) {
            return ChallongeSmokeFinding::failed(self::STANDINGS, sprintf('standings for %s whose "rows" is %s.', $label, get_debug_type($rows)));
        }

        if ([] === $rows) {
            return ChallongeSmokeFinding::failed(self::STANDINGS, sprintf('standings for %s with no rows in them.', $label));
        }

        foreach ($rows as $position => $row) {
            if (!is_array($row) || !is_int($row['rank'] ?? null)) {
                return ChallongeSmokeFinding::failed(self::STANDINGS, sprintf(
                    'standings for %s whose row %d carries no whole-number "rank".',
                    $label,
                    $position + 1,
                ));
            }
        }

        return ChallongeSmokeFinding::passed(self::STANDINGS, sprintf('%d rows for %s.', count($rows), $label));
    }

    /**
     * Every part of the capture that holds matches of its own, with the
     * standings that rank it: each group in turn, then `bracket.json` — which
     * is the cut when there are groups and the whole bracket when there are
     * not. The first is the stage whose standings order the event.
     *
     * ChallongeSnapshot::rankingStage() answers the same question and refuses a
     * bracket with more than one group stage, because there is no rule yet for
     * how pools combine into one order. This takes the first and says nothing,
     * which is not the same thing — but a pools bracket is a bracket we cannot
     * import rather than a capture that has changed shape, so it is that
     * method's refusal to raise and not this check's.
     *
     * @param array<string, mixed> $bracket
     * @param list<mixed>          $groups
     *
     * @return non-empty-list<array{string, array<string, mixed>, array<string, mixed>|null}>
     */
    private function collections(array $bracket, array $groups): array
    {
        $collections = [];

        foreach ($this->onlyArrays($groups) as $position => $group) {
            $name = $group['name'] ?? null;

            $collections[] = [
                is_string($name) && '' !== $name ? sprintf('the group stage "%s"', $name) : sprintf('group stage %d', $position + 1),
                $group,
                $this->standingsOf($group, 'standings'),
            ];
        }

        $collections[] = [
            [] === $collections ? 'the bracket' : 'the final stage',
            $bracket,
            $this->standingsOf($bracket, 'module_standings'),
        ];

        return $collections;
    }

    /**
     * @param array<string, mixed> $collection
     *
     * @return ?array<string, mixed>
     */
    private function standingsOf(array $collection, string $key): ?array
    {
        $standings = $collection[$key] ?? null;

        return is_array($standings) ? $standings : null;
    }

    /**
     * @param array<string, mixed> $collection
     *
     * @return list<array<string, mixed>>
     */
    private function everyMatch(array $collection): array
    {
        $matches = [];

        foreach ($this->onlyArrays($collection['matches_by_round'] ?? null) as $round) {
            foreach ($this->onlyArrays($round) as $match) {
                $matches[] = $match;
            }
        }

        foreach ($this->onlyArrays($collection['consolation_matches'] ?? null) as $match) {
            $matches[] = $match;
        }

        $thirdPlace = $collection['third_place_match'] ?? null;

        if (is_array($thirdPlace)) {
            $matches[] = $thirdPlace;
        }

        return $matches;
    }

    /**
     * Whatever of a value is a list of objects, and nothing where it is not.
     *
     * The reader in the pipeline refuses a field of the wrong type outright;
     * this one is a report and so has to keep going, and the expectation the
     * missing entries belong to says what went.
     *
     * @return list<array<string, mixed>>
     */
    private function onlyArrays(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $arrays = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $arrays[] = $item;
            }
        }

        return $arrays;
    }
}
