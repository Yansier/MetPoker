<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Strategy;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Bot\Decision\BotDecisionValidator;
use MetPoker\Domain\Bot\Evaluation\EquityEstimator;
use MetPoker\Domain\Bot\Evaluation\PostflopEvaluator;
use MetPoker\Domain\Bot\Evaluation\PreflopEvaluator;
use MetPoker\Domain\Bot\Evaluation\RiverShowdownProof;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Game\HandPhase;

final class RuleBasedBotStrategy implements BotStrategy
{
    public function __construct(
        private readonly PreflopEvaluator $preflop = new PreflopEvaluator(),
        private readonly PostflopEvaluator $postflop = new PostflopEvaluator(),
        private readonly EquityEstimator $equity = new EquityEstimator(),
        private readonly BotDecisionValidator $validator = new BotDecisionValidator(),
        private readonly RiverShowdownProof $riverProof = new RiverShowdownProof(),
    ) {
    }

    public function decide(BotDecisionContext $context): BotDecision
    {
        $preflop = $context->phase === HandPhase::Preflop;
        $postflop = $preflop ? null : $this->postflop->evaluate($context);
        if ($context->phase === HandPhase::River && $postflop !== null) {
            $guaranteedPayout = $this->riverProof->guaranteedCallPayout($context, $postflop);
            if ($guaranteedPayout !== null && $guaranteedPayout > $context->legal->actualCallAmount) {
                $decision = $this->passiveDecision($context, true, 0);
                $this->validator->validate($decision, $context);
                return $decision;
            }
        }
        $strength = $postflop?->strength ?? $this->preflop->evaluate($context);
        $draw = $postflop !== null && ($postflop->flushDraw || $postflop->openEnded || $postflop->gutshot);
        $wetBoard = $postflop !== null && ($postflop->boardPaired || $postflop->boardFlushThreat || $postflop->boardStraightThreat);
        $tuning = $context->profile->tuning;
        $parameters = $context->profile->parameters;

        if ($context->profile->difficulty === BotDifficulty::Easy) {
            $strength = round($strength * 8) / 8;
        }
        $samples = 0;
        if ($tuning->equitySamples > 0) {
            $estimate = $this->equity->estimate($context, $tuning->equitySamples);
            $samples = $estimate->samples;
            $fairShare = 1.0 / ($context->opponentCount() + 1);
            $equitySignal = self::unit(0.50 + 0.86 * ($estimate->equity - $fairShare));
            $strength += $tuning->equityWeight * ($equitySignal - $strength);
        }
        $position = $context->position();
        $strength = self::unit($strength + ($position - 0.5) * $tuning->positionWeight);
        $call = $context->legal->actualCallAmount;
        $effectiveStack = $context->effectiveStack();
        $commitmentPressure = $call / max(1, $effectiveStack);
        $threshold = $preflop
            ? $parameters->entryThreshold
            : $parameters->callThreshold;
        if ($call > 0) {
            $threshold += $tuning->potOddsWeight * ($context->potOdds() - 0.20);
            $threshold += $parameters->foldPressure * (
                $tuning->effectiveStackWeight * $commitmentPressure
                + 0.025 * min(3, $context->aggressiveActionsThisRound)
            );
        }
        $threshold = self::unit($threshold);
        $canContinue = $call === 0 || $strength >= $threshold;

        if ($call > 0 && abs($strength - $threshold) <= 0.13
            && $this->roll($context, $tuning->suboptimalProbability)) {
            $canContinue = !$canContinue;
        }

        [$intent, $probability] = $this->aggression(
            $context, $strength, $canContinue, $draw, $wetBoard, $position, $commitmentPressure,
        );
        $attack = $probability > 0.0 ? $this->aggressiveDecision($context, $strength, $wetBoard, $samples, $intent) : null;
        $decision = $attack !== null && $this->roll($context, $probability)
            ? $attack
            : $this->passiveDecision($context, $canContinue, $samples);
        $this->validator->validate($decision, $context);
        return $decision;
    }

    /** @return array{string, float} */
    private function aggression(
        BotDecisionContext $context,
        float $strength,
        bool $canContinue,
        bool $draw,
        bool $wetBoard,
        float $position,
        float $commitmentPressure,
    ): array {
        $legal = $context->legal;
        $parameters = $context->profile->parameters;
        $tuning = $context->profile->tuning;
        if (!$legal->hasRespondingOpponent || !$legal->raiseReopened) {
            return ['value', 0.0];
        }

        $preflop = $context->phase === HandPhase::Preflop;
        $facing = $legal->actualCallAmount > 0;
        $valueThreshold = $preflop ? max(0.53, $parameters->entryThreshold) : 0.55;
        $valueThreshold += $wetBoard ? 0.32 * $tuning->positionWeight : 0.0;
        $valueThreshold += $facing ? 0.045 : 0.0;
        if ($canContinue && $strength >= $valueThreshold) {
            $probability = $parameters->aggression * 0.54 + $parameters->valueBet * 0.28;
            $probability += ($strength - $valueThreshold) * 0.25 * $parameters->aggression;
            if ($facing) {
                $probability *= 0.25 + 0.75 * $parameters->raiseTendency;
            }
            return ['value', self::unit($probability)];
        }
        if ($preflop || $commitmentPressure > 0.27) {
            return ['bluff', 0.0];
        }

        // Additional opponents make an immediate fold less likely.
        $fieldFactor = 1.0 / (1.0 + 0.43 * ($context->opponentCount() - 1));
        if ($draw && ($canContinue || $context->potOdds() < 0.27)) {
            $chance = $parameters->semiBluff * (0.32 + 0.25 * $position) * $fieldFactor;
            return ['semi_bluff', $chance * ($facing ? $parameters->raiseTendency * 0.50 : 1.0)];
        }
        if ($strength < 0.47 && (!$facing || ($context->potOdds() <= 0.20 && $context->aggressiveActionsThisRound < 2))) {
            $chance = $parameters->bluff * (0.30 + 0.23 * $position) * $fieldFactor;
            if ($wetBoard) {
                $chance *= 0.76;
            }
            return ['bluff', $chance * ($facing ? $parameters->raiseTendency * 0.42 : 1.0)];
        }
        return ['bluff', 0.0];
    }

    private function aggressiveDecision(
        BotDecisionContext $context,
        float $strength,
        bool $wetBoard,
        int $samples,
        string $intent,
    ): ?BotDecision {
        $legal = $context->legal;
        $hero = $context->hero();
        $matchable = 0;
        foreach ($context->players as $player) {
            if ($player->playerId !== $context->playerId && !$player->folded && $player->stack > 0) {
                $matchable = max($matchable, $player->roundCommitted + $player->stack);
            }
        }
        $allInRaises = $legal->allows(ActionType::AllIn) && !self::isAllInCall($legal->allInCategory);
        $allInForValue = $allInRaises && $legal->maximumTarget <= $matchable && $intent === 'value'
            && $strength >= 0.68 && $hero->stack <= 8 * $context->bigBlind;

        $minimum = $legal->minimumBetTarget ?? $legal->minimumRaiseTarget;
        $type = $legal->minimumBetTarget !== null ? ActionType::Bet : ActionType::Raise;
        if ($minimum === null || !$legal->allows($type) || $matchable < $minimum) {
            return $allInForValue
                ? BotDecision::forContext($context, ActionType::AllIn, null, $samples, $intent)
                : null;
        }

        $tuning = $context->profile->tuning;
        $fraction = $context->profile->parameters->potFraction;
        if ($tuning->sizingAdjustment > 0) {
            $fraction += $tuning->sizingAdjustment * ($wetBoard && $intent === 'value' ? 0.75 : -0.30);
            $fraction += $tuning->sizingAdjustment * ($context->decisionRandom->nextInt(0, 4) - 2) / 5;
        }
        $fraction = max(0.25, min(1.0, $fraction));
        $increment = (int) round($context->contestablePotAfterCall() * $fraction);
        $desired = max($minimum, $context->currentBet + $increment);
        if ($allInForValue && $desired >= $legal->maximumTarget) {
            return BotDecision::forContext($context, ActionType::AllIn, null, $samples, $intent);
        }
        $target = min($desired, $matchable, $legal->maximumTarget - 1);
        return BotDecision::forContext($context, $type, $target, $samples, $intent);
    }

    private function passiveDecision(BotDecisionContext $context, bool $canContinue, int $samples): BotDecision
    {
        $legal = $context->legal;
        if ($legal->allows(ActionType::Check)) {
            return BotDecision::forContext($context, ActionType::Check, null, $samples);
        }
        if ($canContinue && $legal->allows(ActionType::Call)) {
            $type = $legal->allows(ActionType::AllIn) && self::isAllInCall($legal->allInCategory)
                ? ActionType::AllIn
                : ActionType::Call;
            return BotDecision::forContext($context, $type, null, $samples);
        }
        return BotDecision::forContext($context, ActionType::Fold, null, $samples);
    }

    private static function isAllInCall(?AllInCategory $category): bool
    {
        return $category === AllInCategory::ShortCall || $category === AllInCategory::FullCall;
    }

    private function roll(BotDecisionContext $context, float $probability): bool
    {
        return $probability > 0.0 && $context->decisionRandom->nextInt(0, 9_999) < $probability * 10_000;
    }

    private static function unit(float $value): float
    {
        return max(0.0, min(1.0, $value));
    }
}
