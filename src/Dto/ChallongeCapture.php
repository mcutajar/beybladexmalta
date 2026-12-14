<?php

declare(strict_types=1);

namespace App\Dto;

use App\Exception\ChallongeFetchException;

/**
 * A Challonge bracket as a browser loaded it: the two JSON documents the
 * bracket page fetches for itself.
 *
 * Since December 2026 the page a plain client can download carries only a
 * summary, and the bracket arrives afterwards from `/api/iris/…`, which
 * answers anything that is not a browser with Cloudflare's bot check. Nothing
 * here gets around that. A browser opens the bracket the ordinary way and the
 * two documents are saved from it — ChallongeUrl::bracketJsonUrl() and
 * ::groupStageJsonUrl() say where — and this is what they are read into.
 *
 * Both are required, every time. `group_stage.json` is `{"groups":[]}` for a
 * bracket with no group stage, so asking for it costs nothing, while letting
 * it be optional would let a Swiss stage go missing without a word: a capture
 * of a cut alone is a perfectly well-formed bracket of eight.
 */
final class ChallongeCapture
{
    public const string BRACKET = 'bracket.json';

    public const string GROUP_STAGE = 'group_stage.json';

    /**
     * What a challenge page says instead of serving the JSON. Pasting one of
     * these is the likeliest mistake there is, so it is named rather than
     * reported as a parse error at character 1.
     */
    private const BOT_CHECK_MARKERS = [
        'Just a moment...',
        'Verifying you are human',
        'Checking your browser',
        'cf-browser-verification',
        'Attention Required! | Cloudflare',
        'Enable JavaScript and cookies to continue',
    ];

    /**
     * @param array<string, mixed> $bracket    `bracket.json`: the tournament, and the stage at the top level —
     *                                         the cut when there is a group stage, the whole bracket otherwise
     * @param array<string, mixed> $groupStage `group_stage.json`: `{"groups": [...]}`, empty for a one-stage bracket
     */
    public function __construct(
        public readonly array $bracket,
        public readonly array $groupStage,
    ) {
    }

    /**
     * @throws ChallongeFetchException when either document is not the JSON object a browser would have saved
     */
    public static function fromJson(string $bracket, string $groupStage): self
    {
        return new self(
            self::decode($bracket, self::BRACKET),
            self::decode($groupStage, self::GROUP_STAGE),
        );
    }

    /**
     * One of the two documents, decoded, or a sentence saying what it is
     * instead.
     *
     * @return array<string, mixed>
     *
     * @throws ChallongeFetchException
     */
    public static function decode(string $json, string $document): array
    {
        if ('' === trim($json)) {
            throw new ChallongeFetchException(sprintf('%s is empty.', $document));
        }

        foreach (self::BOT_CHECK_MARKERS as $marker) {
            if (false !== stripos($json, $marker) && !str_starts_with(ltrim($json), '{')) {
                throw new ChallongeFetchException(sprintf('%s is Cloudflare\'s "%s" page rather than the bracket. Open the bracket in a browser first and save the document from the same browser.', $document, $marker));
            }
        }

        try {
            $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ChallongeFetchException(sprintf('%s is not JSON: %s.', $document, $exception->getMessage()), previous: $exception);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new ChallongeFetchException(sprintf('%s decodes to %s rather than an object.', $document, get_debug_type($decoded)));
        }

        return $decoded;
    }
}
