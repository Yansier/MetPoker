<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Decision;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Betting\LegalActions;

final class BotDecisionValidator
{
    public function validate(BotDecision $decision, BotDecisionContext $context): void
    {
        $this->validateForTurn($decision, $context->handId, $context->turnId, $context->playerId, $context->legal);
    }

    public function validateForTurn(
        BotDecision $decision,
        string $handId,
        ?string $turnId,
        ?string $playerId,
        LegalActions $legal,
    ): void {
        if ($decision->handId !== $handId || $decision->turnId !== $turnId || $decision->playerId !== $playerId) {
            throw new InvalidBotDecision('Decision does not match the current hand, turn and player.');
        }
        if (!$legal->allows($decision->type)) {
            throw new InvalidBotDecision('The engine does not permit that action.');
        }

        match ($decision->type) {
            ActionType::Bet => $this->validateTarget($decision, $legal->minimumBetTarget, $legal),
            ActionType::Raise => $this->validateTarget($decision, $legal->minimumRaiseTarget, $legal),
            ActionType::AllIn => $this->validateAllIn($decision, $legal),
            default => $decision->targetRoundTotal === null
                ?: throw new InvalidBotDecision('This action cannot specify a target.'),
        };
    }

    private function validateTarget(BotDecision $decision, ?int $minimum, LegalActions $legal): void
    {
        $target = $decision->targetRoundTotal;
        if (!$legal->hasRespondingOpponent || ($decision->type === ActionType::Raise && !$legal->raiseReopened)
            || $minimum === null || $target === null || $target < $minimum || $target >= $legal->maximumTarget) {
            throw new InvalidBotDecision('Target is outside the legal non-all-in range.');
        }
    }

    private function validateAllIn(BotDecision $decision, LegalActions $legal): void
    {
        $category = $legal->allInCategory;
        if ($category === null || ($decision->targetRoundTotal !== null && $decision->targetRoundTotal !== $legal->maximumTarget)) {
            throw new InvalidBotDecision('Invalid all-in target or category.');
        }
        $isCall = $category === AllInCategory::ShortCall || $category === AllInCategory::FullCall;
        if (!$isCall && (!$legal->hasRespondingOpponent || !$legal->raiseReopened)) {
            throw new InvalidBotDecision('An aggressive all-in requires an opponent response and raise rights.');
        }
    }
}
