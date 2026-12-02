<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

final readonly class PreparedCommand
{
    public function __construct(
        public \Closure $persist,
        public \Closure $install,
        public ?\Closure $onBusy = null,
        public ?\Closure $onFailure = null,
        public ?string $kind = null,
    ) {
    }
}
