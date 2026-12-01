<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

enum PairPosition: string
{
    case Overpair = 'overpair';
    case Top = 'top';
    case Middle = 'middle';
    case Low = 'low';
}
