<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\BracketAnswers;
use App\Dto\ChallongeUrl;
use App\Repository\PlayerRepository;
use App\Repository\SeasonRepository;
use App\Service\AliasRejectionService;
use App\Service\AliasService;
use App\Service\BladerService;
use App\Service\BracketImportService;
use App\Service\BracketPreviewer;
use App\Service\ChallongeArchiveService;
use App\Service\ChallongeCaptureReader;
use App\Service\ChallongeEventFinder;
use App\Service\ChallongeSnapshotWriter;
use App\Service\TournamentImportService;
use App\Tests\Factory\PlayerAliasFactory;
use App\Tests\Factory\PlayerAliasRejectionFactory;
use App\Tests\Factory\PlayerFactory;
use App\Tests\Factory\TournamentFactory;
use App\Tests\Factory\TournamentResultFactory;
use App\Tests\Story\SeasonStory;
use App\Tests\Support\AdminPageTestCase;
use App\Tests\Support\ChallongeCaptures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Attribute\WithStory;

/**
 * The second way into `/admin/import`, driven the way somebody uses it.
 *
 * The fixture bracket is four entrants over a Swiss group and a cut, and the
 * league is set up so that two of the four names read straight through — one
 * by its own spelling, one through an alias — and two do not. That is the
 * shape of every real bracket in miniature, and it is the only shape worth
 * testing: a preview with nothing to answer proves nothing about the rule the
 * whole epic turns on.
 */
#[ResetDatabase]
#[WithStory(SeasonStory::class)]
final class BracketImportControllerTest extends AdminPageTestCase
{
    private const PAGE = '/admin/import';

    private const TITLE = 'Bracket Test Cup';

    private const DATE = '2026-08-16';

    private const SEASON = 'paid-season';

    /**
     * The two entrants the league can already read: one under its own name,
     * one through an alias somebody filed earlier.
     */
    private const KNOWN = 'Obelix';

    private const ALIASED = 'Sanya';

    private const ALIAS = 'Sanya0207';

    /**
     * The two it cannot. Both finish below the podium in the fixture, which is
     * where the unreadable names really are: fifty-two spellings across the
     * captured brackets reach nobody and every one of them finished eleventh
     * or worse.
     */
    private const UNKNOWN = 'Guy "The {Bracket}" \o/';

    private const UNKNOWN_KEY = 'guythebracketo';

    private const MISSPELLED = 'giglio15 (invitation pending)';

    private const MISSPELLED_KEY = 'giglio15';

    public function testTheEntryFormOffersEverySeason(): void
    {
        $client = $this->createBrowser();

        $client->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSeasonIsSelectable('bracket_import', 'paid-season');
        self::assertSeasonIsSelectable('bracket_import', 'free-season');
    }

    public function testTheTextareaFormIsStillThere(): void
    {
        $client = $this->createBrowser();

        $client->request('GET', self::PAGE);

        self::assertSelectorExists('form[name="bracket_import"]');
        self::assertSelectorExists('form[name="import_tournament"]');
    }

    public function testFetchingABracketWritesNothing(): void
    {
        $this->league();

        $crawler = $this->fetchBracket($this->createBrowser());

        self::assertResponseIsSuccessful();

        // The counts that prove the right bracket came back.
        self::assertSelectorTextContains('body', '7');
        self::assertSelectorTextContains('body', '90');

        // Both readable names resolved; both unreadable ones are questions.
        self::assertCount(2, $crawler->filter('fieldset'));

        // Every row can reach a blader the buttons do not show.
        self::assertCount(2, $crawler->filter('select[name^="elsewhere["]'));
        self::assertSelectorTextContains('body', self::UNKNOWN);
        self::assertSelectorTextContains('body', self::MISSPELLED);

        // And the ledger lines are shown before, not after.
        self::assertSelectorTextContains('body', 'app:import-tournament');
        self::assertSelectorTextContains('body', 'app:archive-challonge');

        self::assertNoEventWasImported();
        self::assertNobodyWasInvented();
        self::assertLedgerIsEmpty();
        self::assertFileDoesNotExist($this->snapshotPath());
        self::assertFileDoesNotExist($this->importPath());
    }

    public function testTrackingJunkNeverEntersTheStoredBracketUrl(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket(
            $client,
            url: 'https://www.challonge.com/'.ChallongeCaptures::SLUG.'?fbclid=tracking#standings',
        );

        $this->confirm($client, $crawler, $this->everyNameAnswered());

        $this->assertRedirectsToImportedTournament();

        $canonical = 'https://challonge.com/'.ChallongeCaptures::SLUG;

        self::assertSame($canonical, self::findTournament(self::TITLE)->getChallongeUrl());
        self::assertStringContainsString('--challonge='.escapeshellarg($canonical), implode("\n", $this->ledgerLines()));
        self::assertStringNotContainsString('fbclid', implode("\n", $this->ledgerLines()));
    }

    /**
     * The safe way round. An unnecessary blader is a duplicate row you can see
     * and merge; an unnecessary alias welds two people together and cannot be
     * undone. So the screen answers the first kind and never the second.
     */
    public function testANameWithNothingCloseArrivesAnsweredAsSomebodyNew(): void
    {
        $this->league();

        $this->fetchBracket($this->createBrowser());

        self::assertSelectorExists(sprintf(
            'input[name="decision[%s]"][value="create"][checked]',
            self::UNKNOWN_KEY,
        ));

        // And it is folded away, because it is not asking anything.
        self::assertSelectorTextContains('body', '1 with nothing close');
    }

    public function testANameWithASuggestionIsNeverAnsweredForYou(): void
    {
        $this->league();

        $crawler = $this->fetchBracket($this->createBrowser());

        $group = $crawler->filter(sprintf('input[name="decision[%s]"]', self::MISSPELLED_KEY));

        self::assertGreaterThan(1, $group->count(), 'The suggestion, new blader and not-a-person.');
        self::assertCount(0, $group->filter('[checked]'), 'Nothing is pre-selected.');

        // The browser refuses to submit until it is answered.
        self::assertSelectorExists(sprintf('input[name="decision[%s]"][required]', self::MISSPELLED_KEY));

        // The suggestion is offered first, and says why.
        self::assertSelectorTextContains('body', 'Giglio');
        self::assertSelectorTextContains('body', 'edits from');
    }

    /**
     * The point of seeding: only the names with a suggestion cost anything.
     */
    public function testOnlyTheSuggestedNameHasToBeAnswered(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::MISSPELLED_KEY.']' => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
        ]);

        $this->assertRedirectsToImportedTournament();

        // The seeded row still created its blader, and the flash says so.
        PlayerFactory::assert()->exists(['name' => self::UNKNOWN]);

        $this->assertFlashSays($client, '1 blader created (1 by default)');
    }

    /**
     * The `Orteborn` shape: nothing came close, so the row arrives answered as
     * somebody new — but it is three edits from a blader the league has, which
     * is past the suggestion threshold. The dropdown behind "someone else" is
     * the only way to say so, and it is a separate field from the buttons, so
     * this is also the test that the two are folded back into one answer.
     */
    public function testTheDropdownReachesABladerTheButtonsCannotShow(): void
    {
        $this->league();

        $stranger = PlayerFactory::createOne(['name' => 'Otrebor']);

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::MISSPELLED_KEY.']' => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
            'decision['.self::UNKNOWN_KEY.']' => 'else',
            'elsewhere['.self::UNKNOWN_KEY.']' => 'blader:'.$stranger->getId(),
        ]);

        $this->assertRedirectsToImportedTournament();

        // Nobody was invented: the spelling became an alias of a blader on record.
        PlayerFactory::assert()->count(4);
        PlayerFactory::assert()->notExists(['name' => self::UNKNOWN]);

        self::assertPlacementsScoredInOrder(self::findTournament(self::TITLE), [
            self::KNOWN,
            self::ALIASED,
            'Otrebor',
            'Giglio',
        ]);
    }

    /**
     * Handing over to the dropdown without picking anybody in it answers
     * nothing, which has to read as unanswered rather than as a blank alias.
     */
    public function testHandingOverToAnEmptyDropdownAnswersNothing(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::MISSPELLED_KEY.']' => 'else',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nothing was written');

        self::assertNoEventWasImported();
        self::assertLedgerIsEmpty();
    }

    public function testAnUnansweredNameStopsTheImport(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        /*
         * Submitted exactly as rendered. The seeded row carries its default,
         * the row with a suggestion carries nothing, and that is the state a
         * confirm has to refuse.
         */
        $this->confirm($client, $crawler, []);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nothing was written');

        self::assertNoEventWasImported();
        self::assertNobodyWasInvented();
        self::assertLedgerIsEmpty();
        self::assertFileDoesNotExist($this->snapshotPath());
    }

    public function testAnIncorrectPassphraseWritesNothing(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, $this->everyNameAnswered(), passphrase: 'wrong-passphrase');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Authentication failed.');

        self::assertNoEventWasImported();
        self::assertNobodyWasInvented();
        self::assertLedgerIsEmpty();
    }

    public function testConfirmingScoresTheBracketAndArchivesAllOfIt(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, $this->everyNameAnswered());

        $this->assertRedirectsToImportedTournament();

        $tournament = self::findTournament(self::TITLE);

        /*
         * The bracket's own standings order, with the aliased and the newly
         * created names resolved to the bladers the league holds.
         */
        self::assertPlacementsScoredInOrder($tournament, [
            self::KNOWN,
            self::ALIASED,
            self::UNKNOWN,
            'Giglio',
        ]);

        // Obelix won the cut, so first place carries the bonus on top of it.
        self::assertResultAtRank($tournament, rank: 1, bonusPoints: 10, totalPoints: 35);

        // The archive is additive: every entrant row, not just the scoring four.
        self::assertCount(2, $tournament->getStages());

        $this->assertFlashSays($client, 'Imported "Bracket Test Cup" from fixture1');
    }

    public function testConfirmingWritesEveryReplayableLine(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, $this->everyNameAnswered());

        $this->assertRedirectsToImportedTournament();

        self::assertFileExists($this->snapshotPath());
        self::assertFileExists($this->importPath());

        /*
         * The order is the order it replays in: the blader before the alias
         * that spells them and the import that scores them, and the archive
         * after the import it is written against.
         */
        self::assertSame(
            [
                sprintf('php bin/console app:create-blader %s', escapeshellarg(self::UNKNOWN)),
                sprintf('php bin/console app:alias add %s %s', escapeshellarg('Giglio'), escapeshellarg(self::MISSPELLED)),
                sprintf(
                    'php bin/console app:import-tournament %s %s %s --season=%s --challonge=%s --snapshot=%s --knockout=%s',
                    escapeshellarg(self::TITLE),
                    escapeshellarg(self::DATE),
                    escapeshellarg($this->importPath()),
                    escapeshellarg(self::SEASON),
                    escapeshellarg('https://challonge.com/'.ChallongeCaptures::SLUG),
                    escapeshellarg($this->snapshotPath()),
                    escapeshellarg(self::KNOWN),
                ),
                sprintf('php bin/console app:archive-challonge %s', escapeshellarg(ChallongeCaptures::SLUG)),
            ],
            $this->ledgerLines(),
        );

        // The placement file holds the league's names, never the bracket's.
        self::assertSame(
            implode("\n", [self::KNOWN, self::ALIASED, self::UNKNOWN, 'Giglio'])."\n",
            file_get_contents($this->importPath()),
        );
    }

    /**
     * The bracket's finishing order is the one thing here that has never been
     * wrong — eighteen brackets out of eighteen agreed with the placement list
     * somebody typed on the night — so the screen states it rather than
     * offering to overrule it.
     */
    public function testTheFinishingOrderIsNotEditable(): void
    {
        $this->league();

        $crawler = $this->fetchBracket($this->createBrowser());

        self::assertCount(0, $crawler->filter('input[name^="order["]'));
    }

    /**
     * The winner of the cut comes off the bracket and is never asked for: it
     * is the last match of the final stage, which reproduced the hand-typed
     * `--knockout` argument on every event that had one.
     */
    public function testTheKnockoutWinnerIsDetectedRatherThanAsked(): void
    {
        $this->league();

        $crawler = $this->fetchBracket($this->createBrowser());

        self::assertCount(0, $crawler->filter('[name="bracket_confirm[knockoutWinner]"]'));

        // Obelix won the fixture's cut, so the table already says so.
        self::assertSelectorTextContains('tbody tr:first-child', self::KNOWN);
        self::assertSelectorTextContains('tbody tr:first-child', 'KO');
    }

    public function testAnUnresolvedKnockoutWinnerCanBeLinkedBeforeImport(): void
    {
        $this->leagueWithoutWinner();
        $winner = PlayerFactory::createOne(['name' => 'The actual winner']);

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision[obelix]' => 'else',
            'elsewhere[obelix]' => 'blader:'.$winner->getId(),
            ...$this->everyNameAnswered(),
        ]);

        $this->assertRedirectsToImportedTournament();
        self::assertResultAtRank(
            self::findTournament(self::TITLE),
            rank: 1,
            player: 'The actual winner',
            bonusPoints: 10,
        );
    }

    public function testAnUnresolvedKnockoutWinnerCanBeCreatedBeforeImport(): void
    {
        $this->leagueWithoutWinner();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision[obelix]' => 'create',
            ...$this->everyNameAnswered(),
        ]);

        $this->assertRedirectsToImportedTournament();
        self::assertResultAtRank(
            self::findTournament(self::TITLE),
            rank: 1,
            player: self::KNOWN,
            bonusPoints: 10,
        );
    }

    public function testDuplicateResolvedPlacementsAreRefusedBeforeAliasesAreWritten(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::UNKNOWN_KEY.']' => 'else',
            'elsewhere['.self::UNKNOWN_KEY.']' => 'blader:'.PlayerFactory::find(['name' => self::KNOWN])->getId(),
            'decision['.self::MISSPELLED_KEY.']' => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'More than one scoring place resolves to the same blader');
        PlayerAliasFactory::assert()->notExists(['alias' => self::UNKNOWN]);
        self::assertNoEventWasImported();
        self::assertLedgerIsEmpty();
    }

    public function testAnArchiveFailureStillReportsTheCommittedImportAsSuccessful(): void
    {
        $this->league();

        $archive = $this->createMock(ChallongeArchiveService::class);
        $archive->expects(self::once())
            ->method('archive')
            ->willThrowException(new \RuntimeException('The archive ledger failed.'));

        $container = self::getContainer();
        $imports = new BracketImportService(
            $container->get(BracketPreviewer::class),
            $container->get(TournamentImportService::class),
            $archive,
            $container->get(ChallongeSnapshotWriter::class),
            $container->get(ChallongeEventFinder::class),
            $container->get(AliasService::class),
            $container->get(AliasRejectionService::class),
            $container->get(BladerService::class),
            $container->get(PlayerRepository::class),
            $container->get(SeasonRepository::class),
            $container->get('logger'),
        );
        $snapshot = $container->get(ChallongeCaptureReader::class)->read(
            ChallongeUrl::fromString('challonge.com/'.ChallongeCaptures::SLUG),
            ChallongeCaptures::bracket(),
            ChallongeCaptures::groupStage(),
        );

        $outcome = $imports->apply(
            $snapshot,
            'challonge.com/'.ChallongeCaptures::SLUG,
            self::TITLE,
            self::DATE,
            self::SEASON,
            new BracketAnswers([
                self::UNKNOWN_KEY => BracketAnswers::CREATE,
                self::MISSPELLED_KEY => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
            ]),
        );

        self::assertTrue($outcome->wasImported());
        self::assertNull($outcome->archive);
        self::assertPlacementsScoredInOrder(self::findTournament(self::TITLE), [
            self::KNOWN,
            self::ALIASED,
            self::UNKNOWN,
            'Giglio',
        ]);
    }

    /**
     * The placements follow the decisions, so the screen has to be able to
     * show that before anybody approves it — and showing it still writes
     * nothing and needs no passphrase.
     */
    public function testUpdateReDerivesTheTableWithoutWritingAnything(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        // Before: the unresolved name is in the table under the bracket's spelling.
        self::assertSelectorTextContains('body', 'Undecided');

        $form = $crawler->filter('button[name="review"]')->form();
        $form['bracket_confirm[passphrase]'] = '';

        $client->submit($form, [
            'decision['.self::MISSPELLED_KEY.']' => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
        ]);

        self::assertResponseIsSuccessful();

        // After: it reads as the blader, with nothing outstanding and no flash.
        self::assertSelectorTextNotContains('body', 'Undecided');
        self::assertSelectorTextNotContains('body', 'Authentication failed');

        self::assertNoEventWasImported();
        self::assertNobodyWasInvented();
        self::assertLedgerIsEmpty();
        self::assertFileDoesNotExist($this->snapshotPath());
    }

    public function testAnEntrantWhoIsNotAPersonIsDropped(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::UNKNOWN_KEY.']' => 'drop',
            'decision['.self::MISSPELLED_KEY.']' => 'create',
        ]);

        $this->assertRedirectsToImportedTournament();

        PlayerAliasRejectionFactory::assert()->exists([
            'player' => PlayerFactory::find(['name' => 'Giglio']),
            'normalised' => self::MISSPELLED_KEY,
        ]);

        $tournament = self::findTournament(self::TITLE);

        TournamentResultFactory::assert()->count(3);

        /*
         * Nothing renumbers around a dropped Challonge rank, but the league's
         * own placement is the row's place in the list — so the entrant below
         * the dropped one moves up and is paid for third.
         */
        self::assertResultAtRank($tournament, rank: 3, player: 'giglio15', f1Points: 15);
    }

    public function testAChallongeInvitationStatusNeverBecomesPartOfANewBladersName(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $this->confirm($client, $crawler, [
            'decision['.self::UNKNOWN_KEY.']' => 'drop',
            'decision['.self::MISSPELLED_KEY.']' => 'create',
        ]);

        $this->assertRedirectsToImportedTournament();

        PlayerFactory::assert()->exists(['name' => 'giglio15']);
        PlayerFactory::assert()->notExists(['name' => self::MISSPELLED]);
        self::assertContains(
            sprintf('php bin/console app:create-blader %s', escapeshellarg('giglio15')),
            $this->ledgerLines(),
        );
    }

    /**
     * The one question this screen cannot ask. A spelling more than one blader
     * already answers to gets no select at all, because no alias can settle
     * it: two rows for one person is the merge in #56, and a blader whose name
     * shadows an alias is the alias to remove.
     */
    public function testASpellingTwoBladersAnswerToBlocksTheImport(): void
    {
        $this->league();

        PlayerAliasFactory::createOne([
            'player' => PlayerFactory::createOne(['name' => 'Somebody else']),
            'alias' => self::KNOWN,
        ]);

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        self::assertSelectorTextContains('body', 'is how more than one blader is already spelled');
        self::assertCount(0, $crawler->filter('select[name="decision[obelix]"]'));

        $this->confirm($client, $crawler, $this->everyNameAnswered());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Nothing was written');
        self::assertNoEventWasImported();
        self::assertLedgerIsEmpty();
    }

    public function testABracketAnEventAlreadyNamesIsRefused(): void
    {
        $this->league();

        TournamentFactory::createOne([
            'title' => 'The first time round',
            'season' => SeasonStory::paymentSeason(),
            'challongeUrl' => 'https://challonge.com/'.ChallongeCaptures::SLUG,
        ]);

        $client = $this->createBrowser();

        $this->fetchBracket($client);

        self::assertResponseRedirects(self::PAGE);

        $this->assertFlashSays($client, 'was already imported from "fixture1"');
    }

    public function testABracketThatCannotBeReadIsRefusedBeforeAnythingElse(): void
    {
        $this->league();

        $client = $this->createBrowser();

        $this->fetchBracket($client, bracketJson: ChallongeCaptures::CLOUDFLARE_PAGE);

        self::assertResponseRedirects(self::PAGE);

        $this->assertFlashSays($client, 'found that bracket.json is Cloudflare\'s "Just a moment..." page rather than the bracket.');
        self::assertFileDoesNotExist($this->snapshotPath());
    }

    /**
     * Both boxes, every time: a capture without its group stage would be read
     * as the cut alone — a perfectly good bracket of four — and rank the
     * evening by it.
     */
    public function testACaptureWithoutItsGroupStageIsRefused(): void
    {
        $this->league();

        $client = $this->createBrowser();

        $this->fetchBracket($client, groupStageJson: '');

        self::assertResponseRedirects(self::PAGE);

        $this->assertFlashSays($client, 'group_stage.json is empty.');
        self::assertNoEventWasImported();
    }

    public function testALooseDateIsRefusedBeforeTheCaptureIsRead(): void
    {
        $this->league();

        $client = $this->createBrowser();

        $this->fetchBracket($client, date: '16/08/2026');

        self::assertResponseRedirects(self::PAGE);

        $this->assertFlashSays($client, 'Please use the strict format structure YYYY-MM-DD');
    }

    public function testCancellingLeavesNothingToConfirm(): void
    {
        $this->league();

        $client = $this->createBrowser();
        $crawler = $this->fetchBracket($client);

        $client->submit($crawler->filter('button[name="cancel"]')->form());

        self::assertResponseRedirects(self::PAGE);
        self::assertNoEventWasImported();

        // And the draft is gone, so a replayed confirm has nothing to apply.
        $client->request('POST', '/admin/import/bracket/confirm', [
            'bracket_confirm' => ['slug' => ChallongeCaptures::SLUG],
        ]);

        self::assertResponseRedirects(self::PAGE);
        $this->assertFlashSays($client, 'no longer in front of you');
    }

    #[\Override]
    protected function artifactPaths(): array
    {
        return [...parent::artifactPaths(), $this->snapshotPath(), $this->importPath()];
    }

    private function assertRedirectsToImportedTournament(): void
    {
        $tournament = self::findTournament(self::TITLE);

        self::assertResponseRedirects(sprintf('/tournament/%d', $tournament->getId()));
    }

    /**
     * Nobody new. The three bladers are the ones `league()` put there, so a
     * fourth row means the screen invented somebody it was not told to.
     */
    private static function assertNobodyWasInvented(): void
    {
        PlayerFactory::assert()->count(3);
    }

    /**
     * The two bladers the fixture bracket is meant to reach, and the alias
     * that makes the second of them readable.
     */
    private function league(): void
    {
        PlayerFactory::createOne(['name' => self::KNOWN]);
        PlayerFactory::createOne(['name' => 'Giglio']);

        PlayerAliasFactory::createOne([
            'player' => PlayerFactory::createOne(['name' => self::ALIASED]),
            'alias' => self::ALIAS,
        ]);
    }

    private function leagueWithoutWinner(): void
    {
        PlayerFactory::createOne(['name' => 'Giglio']);

        PlayerAliasFactory::createOne([
            'player' => PlayerFactory::createOne(['name' => self::ALIASED]),
            'alias' => self::ALIAS,
        ]);
    }

    /**
     * Every question the fixture asks, answered one of the two ways that
     * write something: one spelling pointed at a blader already on record, one
     * declared to be somebody new.
     *
     * @return array<string, string>
     */
    private function everyNameAnswered(): array
    {
        return [
            'decision['.self::UNKNOWN_KEY.']' => 'create',
            'decision['.self::MISSPELLED_KEY.']' => 'blader:'.PlayerFactory::find(['name' => 'Giglio'])->getId(),
        ];
    }

    private function fetchBracket(
        KernelBrowser $client,
        string $url = 'challonge.com/'.ChallongeCaptures::SLUG,
        string $date = self::DATE,
        ?string $bracketJson = null,
        ?string $groupStageJson = null,
    ): Crawler {
        $this->submitFormAt($client, self::PAGE, [
            'bracket_import[challongeUrl]' => $url,
            'bracket_import[bracketJson]' => $bracketJson ?? ChallongeCaptures::bracket(),
            'bracket_import[groupStageJson]' => $groupStageJson ?? ChallongeCaptures::groupStage(),
            'bracket_import[title]' => self::TITLE,
            'bracket_import[date]' => $date,
            'bracket_import[season]' => self::SEASON,
        ]);

        return $client->getCrawler();
    }

    /**
     * @param array<string, string> $answers the decision and order fields, which live outside
     *                                       the form's own namespace because there are as many
     *                                       of them as the bracket has questions
     */
    private function confirm(
        KernelBrowser $client,
        Crawler $crawler,
        array $answers,
        string $passphrase = self::ADMIN_PASSPHRASE,
    ): void {
        $form = $crawler->filter('form[name="bracket_confirm"]')->form();

        $form['bracket_confirm[passphrase]'] = $passphrase;

        $client->submit($form, $answers);
    }

    /**
     * @return list<string>
     */
    private function ledgerLines(): array
    {
        self::assertFileExists(self::ledgerPath());

        return array_values(array_filter(
            explode("\n", (string) file_get_contents(self::ledgerPath())),
            static fn (string $line): bool => '' !== trim($line),
        ));
    }

    private function snapshotPath(): string
    {
        return sprintf('%s/var/data/challonge/%s.json', self::projectDir(), ChallongeCaptures::SLUG);
    }

    private function importPath(): string
    {
        return sprintf(
            '%s/var/data/imports/%s-bracket-test-cup.txt',
            self::projectDir(),
            self::DATE,
        );
    }
}
