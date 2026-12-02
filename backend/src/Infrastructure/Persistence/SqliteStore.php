<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Persistence;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Store;
use PDO;
use PDOException;
use PDOStatement;

final class SqliteStore implements Store
{
    private const BUSY_TIMEOUT_MS = 5_000;
    private const WRITE_BUDGET_MS = 9_800;
    private int $depth = 0;
    private ?int $deadline = null;
    private int $busyTimeout;

    private function __construct(
        private ?PDO $pdo,
        public readonly string $path,
        public readonly bool $ownedTestFile,
        private readonly bool $realtime,
    ) {
        $this->busyTimeout = $realtime ? 5 : self::BUSY_TIMEOUT_MS;
    }

    public static function open(string $path, bool $create = false, bool $realtime = false): self
    {
        return self::connect($path, $create, false, $realtime);
    }

    public static function temporary(string $directory): self
    {
        $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . 'metpoker-test-' . bin2hex(random_bytes(16)) . '.sqlite';
        return self::connect($path, true, true, false);
    }

    private static function connect(string $path, bool $create, bool $ownedTestFile, bool $realtime): self
    {
        if (PHP_INT_SIZE !== 8 || $path === '' || str_contains($path, "\0")) {
            throw new \InvalidArgumentException('A valid SQLite path and a 64-bit PHP runtime are required.');
        }
        if ($path !== ':memory:') {
            if (!is_file($path)) {
                if (!$create || file_exists($path) || is_link($path)) {
                    throw new \RuntimeException('The SQLite file does not exist or is invalid.');
                }
                self::createExclusiveFile($path);
            } elseif ($ownedTestFile) {
                throw new \RuntimeException('The temporary database target already exists.');
            }
            $path = realpath($path) ?: throw new \RuntimeException('Could not resolve the SQLite file.');
        }
        $pdo = new PDO('sqlite:' . $path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec('PRAGMA busy_timeout=' . ($realtime ? 5 : self::BUSY_TIMEOUT_MS));
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('PRAGMA synchronous=FULL');
        if ((int) $pdo->query('PRAGMA foreign_keys')->fetchColumn() !== 1) {
            throw new \RuntimeException('SQLite foreign key enforcement is required.');
        }
        $store = new self($pdo, $path, $ownedTestFile, $realtime);
        if ($path !== ':memory:' && $store->one("SELECT name FROM sqlite_schema WHERE name NOT GLOB 'sqlite_*' LIMIT 1") === null
            && $store->one('PRAGMA application_id')['application_id'] === 0) {
            $store->enableWal();
        }
        return $store;
    }

    /** Existing files can switch modes after the migration runner identifies the database. */
    public function enableWal(): void
    {
        if ($this->path !== ':memory:' && $this->one('PRAGMA journal_mode')['journal_mode'] !== 'wal'
            && $this->one('PRAGMA journal_mode=WAL')['journal_mode'] !== 'wal') {
            throw new \RuntimeException('The SQLite file could not use WAL.');
        }
    }

    public function close(): void
    {
        if ($this->depth !== 0) {
            throw new \LogicException('Cannot close a SQLite connection during a write transaction.');
        }
        $this->pdo = null;
    }

    public static function createExclusiveFile(string $path): void
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new \RuntimeException('Cannot create a new private file at the selected target.');
        }
        fclose($file);
    }

    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->statement($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function all(string $sql, array $params = []): array
    {
        return $this->statement($sql, $params)->fetchAll();
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->statement($sql, $params)->rowCount();
    }

    /** SQL migration or operation script chosen by the server, never by a request. */
    public function script(string $sql): void
    {
        $this->respectDeadline();
        $this->pdo->exec($sql);
    }

    public function write(callable $work): mixed
    {
        if ($this->depth > 0) {
            return $this->savepoint($work);
        }

        $this->deadline = hrtime(true) + ($this->realtime ? 100 : self::WRITE_BUDGET_MS) * 1_000_000;
        try {
            while (true) {
                try {
                    $this->script('BEGIN IMMEDIATE');
                    $this->depth = 1;
                    $result = $work($this);
                    $this->script('COMMIT');
                    return $result;
                } catch (\Throwable $error) {
                    if ($this->depth > 0) {
                        $this->pdo->exec('ROLLBACK');
                    }
                    if (!$error instanceof PDOException || !self::isBusy($error)) {
                        throw $error;
                    }
                    if ($this->realtime || hrtime(true) >= $this->deadline) {
                        throw new ApplicationError('DATABASE_BUSY', 503, ['retry_after' => 1]);
                    }
                    $remainingUs = intdiv($this->deadline - hrtime(true), 1_000);
                    if ($remainingUs > 0) {
                        usleep(min($remainingUs, random_int(5_000, 25_000)));
                    }
                } finally {
                    $this->depth = 0;
                }
            }
        } finally {
            $this->deadline = null;
            $this->setBusyTimeout($this->realtime ? 5 : self::BUSY_TIMEOUT_MS);
        }
    }

    private function savepoint(callable $work): mixed
    {
        $name = 'nested_' . $this->depth++;
        $this->pdo->exec('SAVEPOINT ' . $name);
        try {
            $result = $work($this);
            $this->pdo->exec('RELEASE ' . $name);
            return $result;
        } catch (\Throwable $error) {
            $this->pdo->exec('ROLLBACK TO ' . $name);
            $this->pdo->exec('RELEASE ' . $name);
            throw $error;
        } finally {
            --$this->depth;
        }
    }

    private function statement(string $sql, array $params): PDOStatement
    {
        $this->respectDeadline();
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $index => $value) {
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                is_string($value) => PDO::PARAM_STR,
                default => throw new \InvalidArgumentException('SQL parameters must be an integer, boolean, string or null.'),
            };
            $statement->bindValue(is_int($index) ? $index + 1 : $index, $value, $type);
        }
        $statement->execute();
        return $statement;
    }

    private function respectDeadline(): void
    {
        if ($this->deadline === null) {
            return;
        }
        $ms = intdiv($this->deadline - hrtime(true), 1_000_000);
        if ($ms <= 0) {
            throw new ApplicationError('DATABASE_BUSY', 503, ['retry_after' => 1]);
        }
        $this->setBusyTimeout(min($this->realtime ? 5 : self::BUSY_TIMEOUT_MS, $ms));
    }

    private function setBusyTimeout(int $timeout): void
    {
        if ($timeout !== $this->busyTimeout) {
            $this->pdo->exec('PRAGMA busy_timeout=' . $timeout);
            $this->busyTimeout = $timeout;
        }
    }

    private static function isBusy(PDOException $error): bool
    {
        return in_array(((int) ($error->errorInfo[1] ?? 0)) & 255, [5, 6], true);
    }
}
