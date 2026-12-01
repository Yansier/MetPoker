<?php

declare(strict_types=1);

namespace MetPoker\Application\Bot;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Bot\Decision\BotDecisionValidator;
use MetPoker\Domain\Bot\Decision\InvalidBotDecision;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Exception\PokerException;
use MetPoker\Domain\Poker\Game\PokerHand;

final class BotDecisionRunner
{
    public function __construct(private readonly BotDecisionValidator $validator = new BotDecisionValidator())
    {
    }

    public function decide(BotStrategy $strategy, BotDecisionContext $context): BotDecisionOutcome
    {
        try {
            $decision = $strategy->decide($context);
        } catch (PokerException $error) {
            throw $error;
        } catch (InvalidBotDecision) {
            return $this->fallback($context, BotFallbackReason::InvalidDecision);
        } catch (\Throwable) {
            return $this->fallback($context, BotFallbackReason::StrategyException);
        }

        try {
            $this->validator->validate($decision, $context);
        } catch (InvalidBotDecision) {
            return $this->fallback($context, BotFallbackReason::InvalidDecision);
        }
        return new BotDecisionOutcome($decision);
    }

    public function toPlayerAction(PokerHand $hand, BotDecision $decision): PlayerAction
    {
        $turn = $hand->turnId();
        $player = $hand->currentPlayerId();
        if ($turn === null || $player === null) {
            throw new InvalidBotDecision('The engine is not waiting for an action.');
        }

        $this->validator->validateForTurn($decision, $hand->handId(), $turn, $player, $hand->legalActions());
        return new PlayerAction(
            $decision->handId, $decision->turnId, $decision->playerId, $decision->type,
            $decision->type === ActionType::AllIn ? null : $decision->targetRoundTotal,
        );
    }

    private function fallback(BotDecisionContext $context, BotFallbackReason $reason): BotDecisionOutcome
    {
        $action = match (true) {
            $context->legal->allows(ActionType::Check) => ActionType::Check,
            $context->legal->allows(ActionType::Fold) => ActionType::Fold,
            default => throw new InvariantViolation('A bot turn has no legal safe fallback.'),
        };
        $decision = BotDecision::forContext($context, $action);
        $this->validator->validate($decision, $context);
        return new BotDecisionOutcome($decision, $reason);
    }
}
