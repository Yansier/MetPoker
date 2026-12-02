<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Infrastructure\PhaseTwo\RuntimePaths;

final class AuthorityLock
{
    private function __construct(private $handle)
    {
    }

    public static function acquire(string $databasePath): self
    {
        $path = RuntimePaths::outsidePublic($databasePath);
        $lock = (realpath($path) ?: $path) . '.authority.lock';
        if (is_link($lock) || (file_exists($lock) && !is_file($lock))) {
            throw new \RuntimeException('Invalid authority lock file.');
        }
        $mask = umask(0077);
        try {
            $handle = @fopen($lock, 'c+b');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw new \RuntimeException('Unable to open the authority lock file.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new ApplicationError('AUTHORITY_ALREADY_RUNNING', 409);
        }
        return new self($handle);
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}
