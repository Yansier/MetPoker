<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Persistence;

use MetPoker\Application\Persistence\Clock;

final class MigrationRunner
{
    private const APPLICATION_ID = 0x4D504B52;

    public function __construct(
        private readonly SqliteStore $store,
        private readonly string $directory,
        private readonly Clock $clock,
    ) {
    }

    /** @return list<array{version: int, name: string, applied: bool}> */
    public function status(): array
    {
        $files = $this->files();
        $applied = $this->appliedVersions($files);
        return array_values(array_map(
            static fn (array $file): array => [
                'version' => $file['version'], 'name' => $file['name'], 'applied' => isset($applied[$file['version']]),
            ],
            $files,
        ));
    }

    public function verify(): void
    {
        foreach ($this->status() as $migration) {
            if (!$migration['applied']) {
                throw new \RuntimeException('SQLite schema is not at the required migration version.');
            }
        }
        $this->store->enableWal();
    }

    /** @return list<array{version: int, name: string, applied: bool}> */
    public function migrate(): array
    {
        $files = $this->files();
        $this->appliedVersions($files);
        $this->store->enableWal();
        $this->store->write(function () use ($files): void {
            $applied = $this->appliedVersions($files);
            $this->store->script('PRAGMA application_id=' . self::APPLICATION_ID);
            $this->store->script(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version INTEGER PRIMARY KEY CHECK (version > 0),
                    name TEXT NOT NULL UNIQUE,
                    checksum TEXT NOT NULL CHECK (length(checksum) = 64),
                    applied_at INTEGER NOT NULL
                ) STRICT',
            );
            foreach ($files as $version => $file) {
                if (isset($applied[$version])) {
                    continue;
                }
                $this->store->script($file['up']);
                $this->store->execute(
                    'INSERT INTO schema_migrations (version,name,checksum,applied_at) VALUES (?,?,?,?)',
                    [$version, $file['name'], $file['checksum'], $this->clock->now()],
                );
            }
        });
        return $this->status();
    }

    public function rollbackForTests(int $target = 0): array
    {
        if (!$this->store->ownedTestFile) {
            throw new \LogicException('Rollback requires a new temporary database owned by this process.');
        }
        $files = $this->files();
        $this->store->write(function () use ($files, $target): void {
            $applied = $this->appliedVersions($files);
            if ($target < 0 || $target > count($applied)) {
                throw new \InvalidArgumentException('Invalid rollback target version.');
            }
            foreach (array_reverse($applied, true) as $version => $_) {
                if ($version <= $target) {
                    break;
                }
                $this->store->script($files[$version]['down']);
                $this->store->execute('DELETE FROM schema_migrations WHERE version=?', [$version]);
            }
        });
        return $this->status();
    }

    private function files(): array
    {
        $entries = glob($this->directory . DIRECTORY_SEPARATOR . '*.sql');
        if ($entries === false || $entries === []) {
            throw new \RuntimeException('Migration files are unavailable.');
        }
        $files = [];
        foreach ($entries as $entry) {
            if (str_ends_with($entry, '.down.sql')) {
                continue;
            }
            if (preg_match('/^([0-9]{3})_([a-z][a-z0-9_]+)\.sql$/D', basename($entry), $match) !== 1) {
                throw new \RuntimeException('Unexpected migration filename.');
            }
            $version = (int) $match[1];
            $downPath = substr($entry, 0, -4) . '.down.sql';
            if (isset($files[$version]) || !is_file($downPath)) {
                throw new \RuntimeException('Duplicate migration version or missing test rollback.');
            }
            $up = file_get_contents($entry);
            $down = file_get_contents($downPath);
            if ($up === false || $down === false || trim($up) === '' || trim($down) === '') {
                throw new \RuntimeException('A migration SQL file is missing or empty.');
            }
            // Normalize repository checkout line endings so Windows and Linux use the same checksum.
            $up = str_replace("\r\n", "\n", $up);
            $down = str_replace("\r\n", "\n", $down);
            $files[$version] = [
                'version' => $version, 'name' => $match[2], 'up' => $up, 'down' => $down,
                'checksum' => hash('sha256', $up . "\0" . $down),
            ];
        }
        ksort($files, SORT_NUMERIC);
        if ($files === [] || array_keys($files) !== range(1, count($files))) {
            throw new \RuntimeException('Migration versions must be contiguous.');
        }
        return $files;
    }

    private function appliedVersions(array $files): array
    {
        $application = $this->store->one('PRAGMA application_id')['application_id'];
        $table = $this->store->one("SELECT name FROM sqlite_schema WHERE type='table' AND name='schema_migrations'");
        if ($table === null) {
            if ($application !== 0
                || $this->store->one("SELECT name FROM sqlite_schema WHERE name NOT GLOB 'sqlite_*' LIMIT 1") !== null) {
                throw new \RuntimeException('Refusing to migrate a database with unknown schema.');
            }
            return [];
        }
        if ($application !== self::APPLICATION_ID) {
            throw new \RuntimeException('Refusing to migrate a database with unknown schema identity.');
        }
        $applied = [];
        foreach ($this->store->all('SELECT version,name,checksum FROM schema_migrations ORDER BY version') as $row) {
            $version = count($applied) + 1;
            if ($row['version'] !== $version || !isset($files[$version])
                || $row['name'] !== $files[$version]['name']
                || !hash_equals($files[$version]['checksum'], $row['checksum'])) {
                throw new \RuntimeException('Applied migration version or checksum mismatch.');
            }
            $applied[$version] = true;
        }
        if ($applied === [] && $this->store->one(
            "SELECT name FROM sqlite_schema WHERE name NOT GLOB 'sqlite_*' AND name<>'schema_migrations' LIMIT 1",
        ) !== null) {
            throw new \RuntimeException('An unapplied schema contains unexpected objects.');
        }
        return $applied;
    }
}
