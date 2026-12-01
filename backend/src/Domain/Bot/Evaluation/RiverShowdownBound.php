<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

/** A proved result against any compatible opposing hand, with no probabilities. */
enum RiverShowdownBound
{
    case GuaranteedWin;
    case GuaranteedTie;
    case CannotLose;
}
