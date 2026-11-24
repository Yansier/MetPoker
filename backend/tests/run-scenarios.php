<?php

declare(strict_types=1);

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;

require dirname(__DIR__) . '/vendor/autoload.php';

/** @return array<string, mixed> */
function resultSummary(string $name, PokerHand $hand, array $actions): array
{
    $result = $hand->settlement() ?? throw new RuntimeException('Scenario did not settle.');
    return [
        'scenario' => $name,
        'actions' => $actions,
        'board' => $result->board,
        'pots' => array_map(static fn ($award): array => [
            'amount' => $award->pot->amount,
            'eligible' => $award->pot->eligiblePlayerIds,
            'awards' => $award->amountsByPlayer,
        ], $result->potAwards),
        'uncalled_returns' => $result->uncalledReturns,
        'final_stacks' => array_map(static fn ($player): int => $player->finalStack, $result->players),
        'net_profit' => array_map(static fn ($player): int => $player->netGameProfit, $result->players),
        'revealed' => $result->revealedHoleCards,
    ];
}

$scenarios = [];

$headsUp = PokerHand::start(
    'example-heads-up',
    [new Seat('button', 1, 1_000), new Seat('big_blind', 2, 1_000)],
    1,
    50,
    100,
    DeckFactory::withTop(['2C', 'AS', '3D', 'AD', '4C', 'KC', 'QH', 'JS', '5C', '9D', '6C', '7H']),
);
$headsUpActions = ['button call 50', 'big_blind check'];
HandDriver::act($headsUp, ActionType::Call);
HandDriver::act($headsUp, ActionType::Check);
for ($street = 0; $street < 2; ++$street) {
    HandDriver::act($headsUp, ActionType::Check);
    HandDriver::act($headsUp, ActionType::Check);
    $headsUpActions[] = 'street check/check';
}
HandDriver::act($headsUp, ActionType::Check);
HandDriver::act($headsUp, ActionType::Bet, 100);
HandDriver::act($headsUp, ActionType::Call);
$headsUpActions[] = 'river check, button bet 100, call';
$scenarios[] = resultSummary('heads_up_showdown', $headsUp, $headsUpActions);

$cumulative = PokerHand::start(
    'example-cumulative',
    [
        new Seat('A', 1, 150), new Seat('B', 2, 200), new Seat('C', 3, 1_000),
        new Seat('D', 4, 1_000), new Seat('E', 5, 1_000),
    ],
    5,
    50,
    100,
    DeckFactory::withTop(['2C', '3C', '4C', '5C', '6C', '2D', '3D', '4D', '5D', '6D', '7H', 'AS', 'KS', 'QS', '8H', 'JS', '9H', 'TS']),
);
$cumulativeActions = ['C call 100', 'D call 100', 'E fold', 'A all-in 150', 'B all-in 200', 'C raise 300', 'D call 300'];
HandDriver::act($cumulative, ActionType::Call);
HandDriver::act($cumulative, ActionType::Call);
HandDriver::act($cumulative, ActionType::Fold);
HandDriver::act($cumulative, ActionType::AllIn);
HandDriver::act($cumulative, ActionType::AllIn);
HandDriver::act($cumulative, ActionType::Raise, 300);
HandDriver::act($cumulative, ActionType::Call);
while ($cumulative->phase() !== HandPhase::Settled) {
    HandDriver::act($cumulative, ActionType::Check);
}
$cumulativeActions[] = 'remaining streets check through';
$scenarios[] = resultSummary('cumulative_short_all_ins', $cumulative, $cumulativeActions);

$sidePots = PokerHand::start(
    'example-side-pots',
    [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000), new Seat('D', 3, 1_000), new Seat('C', 4, 300)],
    1,
    50,
    100,
    DeckFactory::withTop(['2C', '3C', '4C', '5C', '2D', '3D', '4D', '5D', '6H', 'AS', 'KS', 'QS', '7H', 'JS', '8H', 'TS']),
);
$sideActions = ['C all-in 300', 'A raise 600', 'B all-in 1000', 'D call 1000', 'A fold'];
HandDriver::act($sidePots, ActionType::AllIn);
HandDriver::act($sidePots, ActionType::Raise, 600);
HandDriver::act($sidePots, ActionType::AllIn);
HandDriver::act($sidePots, ActionType::Call);
HandDriver::act($sidePots, ActionType::Fold);
$scenarios[] = resultSummary('multi_layer_side_pot_tie', $sidePots, $sideActions);

echo json_encode($scenarios, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
