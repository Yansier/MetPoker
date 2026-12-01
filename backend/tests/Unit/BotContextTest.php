<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\HandInspector;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class BotContextTest extends TestCase
{
    public function testChangingOpponentCardsBurnsAndFutureCardsLeavesContextAndDecisionUnchanged(): void
    {
        $first = $this->flop(['2C', 'AS', '3C', 'KS', '4C', '7D', '9H', 'JC', '5D', 'TS', '6D', 'QD']);
        $second = $this->flop(['2D', 'AS', '3D', 'KS', '4D', '7D', '9H', 'JC', '5S', 'TH', '6S', 'QS']);
        self::assertNotEquals($first->eventsVisibleTo('other'), $second->eventsVisibleTo('other'));
        self::assertNotSame(HandInspector::burnedCodes($first), HandInspector::burnedCodes($second));
        self::assertNotSame(HandInspector::remainingCodes($first), HandInspector::remainingCodes($second));

        $contextOne = $this->context($first, 'hero');
        $contextTwo = $this->context($second, 'hero');
        self::assertEquals($contextOne, $contextTwo);
        self::assertSame([
            'handId', 'turnId', 'playerId', 'holeCards', 'board', 'phase', 'seatNumber', 'buttonSeat',
            'smallBlind', 'bigBlind', 'players', 'pot', 'currentBet', 'legal', 'profile', 'decisionRandom',
            'samplingRandom', 'aggressiveActionsThisRound',
        ], array_keys(get_object_vars($contextOne)));
        self::assertSame(['AS', 'KS'], array_map(static fn ($card): string => $card->code(), $contextOne->holeCards));
        self::assertSame(['7D', '9H', 'JC'], array_map(static fn ($card): string => $card->code(), $contextOne->board));
        foreach ($contextOne->players as $player) {
            self::assertSame([
                'playerId', 'seatNumber', 'stack', 'roundCommitted', 'netCommitted', 'folded', 'allIn',
            ], array_keys(get_object_vars($player)));
        }

        $strategy = new RuleBasedBotStrategy();
        $firstFuture = HandInspector::remainingCodes($first);
        $secondFuture = HandInspector::remainingCodes($second);
        self::assertEquals($strategy->decide($contextOne), $strategy->decide($contextTwo));
        self::assertSame($firstFuture, HandInspector::remainingCodes($first));
        self::assertSame($secondFuture, HandInspector::remainingCodes($second));
    }

    public function testExtraDecisionsCannotAdvanceTheDeckOrFutureShuffleStream(): void
    {
        $shuffle = new SeededRandomSource(789);
        $referenceShuffle = new SeededRandomSource(789);
        $seats = [new Seat('hero', 2, 1_000), new Seat('other', 9, 1_000)];
        $first = PokerHand::start('first', $seats, 2, 50, 100, Deck::shuffled($shuffle));
        $second = PokerHand::start('first', $seats, 2, 50, 100, Deck::shuffled($referenceShuffle));
        foreach ([$first, $second] as $hand) {
            HandDriver::act($hand, ActionType::Call);
            HandDriver::act($hand, ActionType::Check);
            HandDriver::act($hand, ActionType::Check);
        }

        $strategy = new RuleBasedBotStrategy();
        $context = $this->context($first, 'hero');
        for ($index = 0; $index < 3; ++$index) {
            $strategy->decide($context);
        }

        self::assertSame(HandInspector::remainingCodes($first), HandInspector::remainingCodes($second));
        self::assertSame(Deck::shuffled($shuffle)->remainingCodes(), Deck::shuffled($referenceShuffle)->remainingCodes());
        foreach ([$first, $second] as $hand) {
            HandDriver::act($hand, ActionType::Check);
        }
        self::assertSame($second->boardCodes(), $first->boardCodes());
    }

    public function testShortActorExcludesLargerSidePotFromCallOdds(): void
    {
        $hand = PokerHand::start('side', [
            new Seat('A', 2, 1_000), new Seat('B', 5, 1_000),
            new Seat('hero', 7, 200), new Seat('D', 10, 1_000),
        ], 2, 50, 100, DeckFactory::withTop([]));
        HandDriver::act($hand, ActionType::Raise, 900);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Fold);

        $context = $this->context($hand, 'hero');
        self::assertSame(1_950, $context->pot);
        self::assertSame(800, $context->legal->callAmount);
        self::assertSame(100, $context->legal->actualCallAmount);
        self::assertSame(650, $context->contestablePotAfterCall());
        self::assertEqualsWithDelta(100 / 650, $context->potOdds(), 0.00001);
        self::assertSame(100, $context->effectiveStack());
        self::assertSame(2, $context->opponentCount());
        self::assertSame(1, $context->aggressiveActionsThisRound);
    }

    public function testPositionAndReadOnlySnapshotsForSparseHeadsUpSeats(): void
    {
        $hand = PokerHand::start('sparse', [
            new Seat('hero', 11, 900), new Seat('other', 34, 500),
        ], 11, 25, 50, DeckFactory::withTop([]));
        $seats = $hand->publicSeats();
        $blinds = $hand->blinds();
        self::assertSame([11 => 'hero', 34 => 'other'], $seats);
        self::assertSame(['small' => 25, 'big' => 50], $blinds);
        $seats[34] = 'replacement';
        $blinds['big'] = 9999;
        self::assertSame('other', $hand->publicSeats()[34]);
        self::assertSame(50, $hand->blinds()['big']);

        $button = $this->context($hand, 'hero');
        self::assertSame(0.0, $button->position());
        self::assertSame(475, $button->effectiveStack());
        HandDriver::act($hand, ActionType::Call);
        $bigBlind = $this->context($hand, 'other');
        self::assertSame(1.0, $bigBlind->position());
        self::assertSame(25, $button->hero()->roundCommitted);
        HandDriver::act($hand, ActionType::Check);
        $firstPostflop = $this->context($hand, 'other');
        self::assertSame(0.0, $firstPostflop->position());
        self::assertSame(0, $firstPostflop->aggressiveActionsThisRound);
        HandDriver::act($hand, ActionType::Check);
        self::assertSame(1.0, $this->context($hand, 'hero')->position());
    }

    public function testFactoryRejectsOtherActorAllInFoldedAndSettledPlayers(): void
    {
        $hand = PokerHand::start('who-can-act', [
            new Seat('A', 1, 1_000), new Seat('B', 2, 500),
            new Seat('C', 3, 100), new Seat('D', 4, 1_000),
        ], 1, 50, 100, DeckFactory::withTop([]));
        $this->assertCannotCreate($hand, 'B');
        $this->assertCannotCreate($hand, 'C');
        HandDriver::act($hand, ActionType::Fold);
        $this->assertCannotCreate($hand, 'D');
        HandDriver::act($hand, ActionType::Fold);
        HandDriver::act($hand, ActionType::Fold);
        $this->assertCannotCreate($hand, 'C');
    }

    public function testFactoryRejectsSharedDecisionAndSamplingSource(): void
    {
        $hand = PokerHand::start('rng', [
            new Seat('hero', 2, 1_000), new Seat('other', 9, 1_000),
        ], 2, 50, 100, DeckFactory::withTop([]));
        $random = new SeededRandomSource(42);

        $this->expectException(\InvalidArgumentException::class);
        (new BotDecisionContextFactory())->create($hand, 'hero', $this->profile(), $random, $random);
    }

    private function assertCannotCreate(PokerHand $hand, string $id): void
    {
        try {
            $this->context($hand, $id);
            self::fail('An inactive player received a decision context.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('current acting player', $exception->getMessage());
        }
    }

    /** @param list<string> $top */
    private function flop(array $top): PokerHand
    {
        $hand = PokerHand::start('public-identical', [
            new Seat('hero', 2, 1_000), new Seat('other', 9, 1_000),
        ], 2, 50, 100, DeckFactory::withTop($top));
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Check);
        return $hand;
    }

    private function context(PokerHand $hand, string $actor): BotDecisionContext
    {
        return (new BotDecisionContextFactory())->create($hand, $actor, $this->profile(), new SeededRandomSource(24), new SeededRandomSource(43));
    }

    private function profile(): BotProfile
    {
        return BotProfile::defaults(BotPersonality::Balanced, BotDifficulty::Hard);
    }
}
