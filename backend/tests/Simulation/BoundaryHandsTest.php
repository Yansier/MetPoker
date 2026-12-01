<?php

declare(strict_types=1);

namespace MetPoker\Tests\Simulation;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\SeededRandomSource;
use MetPoker\Tests\Support\SimulationAudit;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('simulation')]
final class BoundaryHandsTest extends TestCase
{
    private const SEED = 20_261_201;
    private const HANDS = 5_000;

    public function testFiveThousandBoundaryHandsAndIllegalCommands(): void
    {
        $random = new SeededRandomSource(self::SEED);
        $started = microtime(true);
        $audit = new SimulationAudit(self::SEED);
        for ($handNumber = 1; $handNumber <= self::HANDS; ++$handNumber) {
            $count = 2 + ($handNumber - 1) % 8;
            $bigBlind = [20, 50, 100][$random->nextInt(0, 2)];
            $smallBlind = intdiv($bigBlind, 2);
            $seats = $this->seats($random, $handNumber, $count, $smallBlind, $bigBlind);
            $button = $seats[$random->nextInt(0, $count - 1)]->seatNumber;
            $commands = [];
            try {
                $hand = PokerHand::start("boundary-{$handNumber}", $seats, $button, $smallBlind, $bigBlind, Deck::shuffled($random));
                $audit->verifyLiveState($hand, $seats);

                for ($actionNumber = 0; $hand->phase() !== HandPhase::Settled; ++$actionNumber) {
                    $audit->verifyActionLimit($actionNumber);
                    $audit->verifyTurn($hand, $seats, $bigBlind, $commands);
                    $legal = $hand->legalActions();
                    $type = $legal->types[$random->nextInt(0, count($legal->types) - 1)];
                    $target = match ($type) {
                        ActionType::Bet => $random->nextInt($legal->minimumBetTarget, $legal->maximumTarget - 1),
                        ActionType::Raise => $random->nextInt($legal->minimumRaiseTarget, $legal->maximumTarget - 1),
                        default => null,
                    };
                    $commands[] = [$hand->currentPlayerId(), $hand->turnId(), $type->value, $target];
                    HandDriver::act($hand, $type, $target);
                    $audit->verifyLiveState($hand, $seats);
                }
                $audit->verifySettlement($hand, $seats, $smallBlind, $bigBlind);
            } catch (\Throwable $exception) {
                self::fail($exception::class . ': ' . $exception->getMessage() . "\n" . json_encode([
                    'seed' => self::SEED, 'hand' => $handNumber, 'button' => $button,
                    'small_blind' => $smallBlind, 'big_blind' => $bigBlind, 'seats' => $seats, 'commands' => $commands,
                ], JSON_THROW_ON_ERROR));
            }
        }
        $audit->finish('boundary', self::SEED, self::HANDS, $started);
    }

    /** @return list<Seat> */
    private function seats(SeededRandomSource $random, int $hand, int $count, int $smallBlind, int $bigBlind): array
    {
        $seats = [];
        $number = $random->nextInt(1, 3);
        for ($index = 0; $index < $count; ++$index) {
            $stack = match (($hand + 3 * $index) % 8) {
                0 => $random->nextInt(1, $smallBlind - 1),
                1 => $smallBlind,
                2 => $random->nextInt($smallBlind + 1, $bigBlind - 1),
                3 => $bigBlind,
                4 => $bigBlind + 1,
                5 => 2 * $random->nextInt($bigBlind, 4 * $bigBlind) + 1,
                6 => $random->nextInt(10 * $bigBlind, 50 * $bigBlind),
                7 => $random->nextInt(1, 4 * $bigBlind),
            };
            $seats[] = new Seat('P' . ($index + 1), $number, $stack);
            $number += $random->nextInt(2, 4);
        }
        return $seats;
    }
}
