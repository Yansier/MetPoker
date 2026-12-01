<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

enum BotDifficulty: string
{
    case Easy = 'easy';
    case Normal = 'normal';
    case Hard = 'hard';
}
