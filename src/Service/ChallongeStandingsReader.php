<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ChallongeStanding;
use App\Exception\ChallongeFetchException;

/**
 * Turns a stage's standings, as the bracket page's JSON states them, into
 * rows — without deciding what any of it means.
 *
 * Challonge sends two shapes. A Swiss or round-robin stage sends a `table`:
 * each row carries its record (`wins`, `losses`, `ties`, `byes`, …) and a
 * `values` map of whatever the organiser chose to rank by (`custom` for the
 * Swiss score, `median buchholz`, `match wins vs tied`). An elimination stage
 * sends rows with a rank and a match history and nothing else. Both carry the
 * spine every row needs: its rank, the entrant it is about by id, their name,
 * a linked account where there is one, and the matches they played.
 *
 * The statistics are kept under the keys Challonge used, flattened into one
 * map and stringified. They are not renamed into the headers the old module
 * page printed above them: those headers were Challonge's renderer at work on
 * these same numbers, and reproducing them here would be guessing at its
 * formatting rules. ChallongeRecordReader is where a column becomes a number.
 */
class ChallongeStandingsReader
{
    /**
     * Fields of a row that are not statistics. Each is either read into the
     * spine above or describes the row rather than the entrant's evening.
     */
    private const SPINE = ['participant_id', 'name', 'user', 'members', 'rank', 'advance', 'trend', 'active', 'values'];

    private readonly ChallongeFields $fields;

    public function __construct()
    {
        $this->fields = new ChallongeFields(
            'Challonge standings field',
            static fn (string $problem): \Throwable => new ChallongeFetchException($problem.' The standings payload has changed shape.'),
        );
    }

    /**
     * @param array<string, mixed> $standings a stage's `standings` or `module_standings` object; empty when the
     *                                        stage has none, which is reported as no rows rather than an error
     *
     * @return list<ChallongeStanding>
     */
    public function read(array $standings): array
    {
        return array_map(
            fn (array $row): ChallongeStanding => $this->row($row),
            $this->fields->arrayListAt($standings, 'rows'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function row(array $row): ChallongeStanding
    {
        $advance = $this->fields->nonEmptyStringAt($row, 'advance');

        return new ChallongeStanding(
            rank: $this->fields->requiredIntAt($row, 'rank'),
            name: $this->fields->nonEmptyStringAt($row, 'name'),
            challongeUser: $this->fields->nonEmptyStringAt($this->fields->arrayAt($row, 'user'), 'username'),
            labels: null === $advance ? [] : [$advance],
            matchIds: $this->matchIds($row),
            columns: $this->columns($row),
            participantId: $this->fields->intAt($row, 'participant_id'),
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<int>
     */
    private function matchIds(array $row): array
    {
        $ids = [];

        foreach ($this->fields->arrayListAt($row, 'trend') as $entry) {
            $id = $this->fields->intAt($entry, 'match_id');

            if (null !== $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Every statistic the row states, in the order Challonge sent them: the
     * record fields first, then the organiser's ranking values.
     *
     * A null is a statistic the row does not have, and is left out rather
     * than written as an empty string — the same as a column the old table
     * did not render. A list or an object where a number belongs is the
     * payload changing shape, and is refused.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, string>
     */
    private function columns(array $row): array
    {
        $columns = [];

        foreach ($row as $key => $value) {
            if (!in_array($key, self::SPINE, true)) {
                $this->keep($columns, (string) $key, $value);
            }
        }

        foreach ($this->fields->arrayAt($row, 'values') as $key => $value) {
            $this->keep($columns, (string) $key, $value);
        }

        return $columns;
    }

    /**
     * @param array<string, string> $columns
     */
    private function keep(array &$columns, string $key, mixed $value): void
    {
        if (null === $value) {
            return;
        }

        if (is_bool($value)) {
            $columns[$key] = $value ? 'true' : 'false';

            return;
        }

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw $this->fields->refuse(sprintf('The standings statistic "%s" is %s, not a number.', $key, get_debug_type($value)));
        }

        $columns[$key] = (string) $value;
    }
}
