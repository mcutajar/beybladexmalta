<?php

declare(strict_types=1);

namespace App\Command\Support;

use App\Dto\ChallongeCapture;
use App\Dto\ChallongeUrl;
use App\Exception\ChallongeFetchException;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The `--bracket` and `--group-stage` options every command that reads a
 * browser capture takes, read the same way by each.
 *
 * A missing option is answered with the address the document is saved from,
 * for the bracket in hand, because that is the question the person asking has
 * to answer next.
 */
final class ChallongeCaptureFiles
{
    public const string HELP = <<<'HELP'
        Challonge serves a bracket's matches and standings to browsers only, so a
        bracket is captured in a browser and read from the two documents it saved:

          <info>--bracket</info>       https://challonge.com/api/iris/tournament/bracket.json?url=<slug>&embed=1
          <info>--group-stage</info>   https://challonge.com/api/iris/tournament/group_stage.json?url=<slug>&embed=1

        Open the bracket itself in the browser first, then open each address in the
        same browser and save what it shows. A bracket on a subdomain is captured from
        that subdomain (<info>https://<subdomain>.challonge.com/api/iris/...</info>). Both
        documents are required: group_stage.json is {"groups":[]} for a bracket with no
        group stage, and leaving it out would leave a Swiss stage out without a word.
        HELP;

    /**
     * @return array{string, string} `bracket.json` and `group_stage.json`, as saved
     *
     * @throws ChallongeFetchException
     */
    public function read(InputInterface $input, ChallongeUrl $url): array
    {
        return [
            $this->document($input, 'bracket', ChallongeCapture::BRACKET, $url->bracketJsonUrl()),
            $this->document($input, 'group-stage', ChallongeCapture::GROUP_STAGE, $url->groupStageJsonUrl()),
        ];
    }

    private function document(InputInterface $input, string $option, string $document, string $savedFrom): string
    {
        $path = $input->getOption($option);

        if (!is_string($path) || '' === $path) {
            throw new ChallongeFetchException(sprintf('Pass --%s with the %s a browser saved from %s.', $option, $document, $savedFrom));
        }

        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;

        if (false === $contents) {
            throw new ChallongeFetchException(sprintf('There is no readable %s at %s.', $document, $path));
        }

        return $contents;
    }
}
