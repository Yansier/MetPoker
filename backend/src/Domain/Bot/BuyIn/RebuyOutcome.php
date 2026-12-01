<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\BuyIn;

enum RebuyOutcome: string
{
    case KeepStack = 'keep_stack';
    case WalletBuyIn = 'wallet_buy_in';
    case TemporaryRefill = 'temporary_refill';
    case Leave = 'leave';
}
