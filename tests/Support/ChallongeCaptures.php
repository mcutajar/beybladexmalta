<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Browser captures of Challonge brackets, as the suite has them.
 *
 * Nothing in the app reaches Challonge — a bracket is captured in a browser
 * and its two documents handed over — so there is no network to fake. These
 * are the documents, in `tests/Fixtures/challonge/captures/<slug>/`:
 *
 * - `fixture1` — a Swiss group stage and a four-player cut with a third-place
 *   playoff, small enough to read. Its names are chosen to be awkward: a
 *   linked account, quotes and braces, and `(invitation pending)`.
 * - `fixture2` — the same shape with no standings anywhere.
 * - `vcxocrcg` — a real evening, captured verbatim from Challonge, whose
 *   snapshot from the old route is in `var/data/challonge/`. It is how the
 *   suite knows the two routes agree.
 */
final class ChallongeCaptures
{
    public const string SLUG = 'fixture1';

    public const string SLUG_WITHOUT_STANDINGS = 'fixture2';

    public const string REAL_SLUG = 'vcxocrcg';

    /**
     * What a browser shows in place of the JSON when the bracket was not
     * opened first, which is the likeliest thing anybody pastes by mistake.
     */
    public const string CLOUDFLARE_PAGE = '<!DOCTYPE html><html><head><title>Just a moment...</title></head><body>Verifying you are human. This may take a few seconds.</body></html>';

    public static function bracketPath(string $slug = self::SLUG): string
    {
        return self::path($slug, 'bracket.json');
    }

    public static function groupStagePath(string $slug = self::SLUG): string
    {
        return self::path($slug, 'group_stage.json');
    }

    public static function bracket(string $slug = self::SLUG): string
    {
        return (string) file_get_contents(self::bracketPath($slug));
    }

    public static function groupStage(string $slug = self::SLUG): string
    {
        return (string) file_get_contents(self::groupStagePath($slug));
    }

    /**
     * `bracket.json` decoded, for a test that changes one field of it.
     *
     * @return array<string, mixed>
     */
    public static function decodedBracket(string $slug = self::SLUG): array
    {
        return self::decode(self::bracket($slug));
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodedGroupStage(string $slug = self::SLUG): array
    {
        return self::decode(self::groupStage($slug));
    }

    /**
     * The options a command takes a capture through.
     *
     * @return array{'--bracket': string, '--group-stage': string}
     */
    public static function options(string $slug = self::SLUG): array
    {
        return [
            '--bracket' => self::bracketPath($slug),
            '--group-stage' => self::groupStagePath($slug),
        ];
    }

    /**
     * @param array<array-key, mixed> $document
     */
    public static function encode(array $document): string
    {
        return json_encode($document, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        \assert(is_array($decoded));

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function path(string $slug, string $document): string
    {
        return sprintf('%s/Fixtures/challonge/captures/%s/%s', dirname(__DIR__), $slug, $document);
    }
}
