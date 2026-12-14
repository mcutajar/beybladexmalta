<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\ChallongeCapture;
use App\Dto\ChallongeSnapshot;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;

/**
 * Turns a browser capture of a Challonge bracket into a snapshot.
 *
 * Nothing in the app reaches Challonge any more. Since December 2026 the page
 * a server can download says only what the bracket is called; the matches and
 * standings come from documents Cloudflare serves to browsers alone. So a
 * browser opens the bracket, the two documents it loads are saved, and this is
 * where they come in — from `app:fetch-challonge`, `app:verify-challonge` and
 * the import screen alike.
 *
 * Every one of those paths reads through here, and here the smoke check runs
 * first, ahead of the parse and the write. A capture whose shape has changed
 * is refused with a sentence rather than half-read, and a path added later
 * inherits the check rather than having to remember it.
 */
class ChallongeCaptureReader
{
    public function __construct(
        private ChallongeSmokeCheck $smokeCheck,
        private ChallongeStoreNormaliser $normaliser,
    ) {
    }

    /**
     * @param string $bracketJson    `bracket.json`, as the browser saved it
     * @param string $groupStageJson `group_stage.json`, as the browser saved it — `{"groups":[]}` for a
     *                               bracket with no group stage
     *
     * @throws ChallongeFetchException when the capture is not the shape this reads, or its two documents are
     *                                 of different brackets
     */
    public function read(ChallongeUrl $url, string $bracketJson, string $groupStageJson, ?\DateTimeImmutable $capturedAt = null): ChallongeSnapshot
    {
        $report = $this->smokeCheck->check($bracketJson, $groupStageJson, $url->bracketUrl());

        if (!$report->passed()) {
            throw new ChallongeFetchException($report->problem());
        }

        $capture = ChallongeCapture::fromJson($bracketJson, $groupStageJson);

        $this->refuseAMismatchedPair($capture);

        return $this->normaliser->normalise(
            capture: $capture,
            url: $url,
            fetchedAt: $capturedAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
        );
    }

    /**
     * The two documents are saved one after the other, and a group stage from
     * one bracket beside the cut of another reads as a perfectly good bracket
     * of neither. Every group-stage match names the tournament it belongs to,
     * so the pair is checked against `bracket.json`'s own id.
     *
     * Which bracket the pair is *of* cannot be checked here — neither
     * document carries the slug — and that is the import preview's job: it
     * shows the entrants and the matches that came back before anything is
     * written.
     */
    private function refuseAMismatchedPair(ChallongeCapture $capture): void
    {
        $tournament = $capture->bracket['tournament'] ?? [];
        $id = is_array($tournament) ? ($tournament['id'] ?? null) : null;

        foreach ((array) ($capture->groupStage['groups'] ?? []) as $group) {
            foreach ((array) (is_array($group) ? ($group['matches_by_round'] ?? []) : []) as $round) {
                foreach ((array) $round as $match) {
                    $belongsTo = is_array($match) ? ($match['tournament_id'] ?? null) : null;

                    if (is_int($belongsTo) && $belongsTo !== $id) {
                        throw new ChallongeFetchException(sprintf('%s and %s are of different brackets: the group stage belongs to tournament %d, the bracket is tournament %s. Save both from the same bracket page.', ChallongeCapture::GROUP_STAGE, ChallongeCapture::BRACKET, $belongsTo, is_int($id) ? (string) $id : 'unknown'));
                    }
                }
            }
        }
    }
}
