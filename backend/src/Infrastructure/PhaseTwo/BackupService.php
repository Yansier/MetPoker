<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\PhaseTwo;

use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;

final class BackupService
{
    private const MAGIC = "MPBK1\n";
    private const CHUNK = 65_536;

    public function __construct(
        private readonly string $migrations,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly string $keyId,
        #[\SensitiveParameter] private readonly string $key,
    ) {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
            || preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $keyId) !== 1) {
            throw new \InvalidArgumentException('Invalid backup key configuration.');
        }
    }

    public function create(SqliteStore $source, string $target): array
    {
        $target = $this->newTarget($target);
        (new MigrationRunner($source, $this->migrations, $this->clock))->verify();
        return $this->inScratch($target, function (string $raw, string $ready) use ($source, $target): array {
            SqliteStore::createExclusiveFile($raw);
            $source->execute('VACUUM INTO ?', [$raw]);
            $snapshot = SqliteStore::open($raw);
            try {
                $audit = $this->verify($snapshot);
            } finally {
                $snapshot->close();
            }
            $this->transfer($raw, $ready, $this->encrypt(...));
            $this->publish($ready, $target);
            return ['format' => 1, 'key_id' => $this->keyId, 'accounting' => $audit];
        });
    }

    public function restore(string $backup, string $target): array
    {
        $backup = RuntimePaths::outsidePublic($backup);
        $target = $this->newTarget($target);
        if (!is_file($backup)) {
            throw new \RuntimeException('The encrypted backup is unavailable.');
        }
        return $this->inScratch($target, function (string $raw, string $ready) use ($backup, $target): array {
            $this->transfer($backup, $raw, $this->decrypt(...));
            $snapshot = SqliteStore::open($raw);
            try {
                $runner = new MigrationRunner($snapshot, $this->migrations, $this->clock);
                $versions = $runner->status();
                if (array_column($versions, 'applied') === [true, true, true, false]
                    && $versions[3]['name'] === 'realtime') {
                    $this->verify($snapshot, verifySchema: false);
                    $runner->migrate();
                }
                $this->verify($snapshot);
                $snapshot->write(function () use ($snapshot): void {
                    $now = $this->clock->now();
                    $snapshot->execute('UPDATE accounts SET auth_generation=auth_generation+1');
                    foreach (['sessions', 'reset_credentials', 'reset_authorizations', 'preauth_sessions', 'guest_sessions', 'invitations'] as $table) {
                        $snapshot->execute("UPDATE {$table} SET revoked_at=? WHERE revoked_at IS NULL", [$now]);
                    }
                    if ($snapshot->one("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='ws_tickets'") !== null) {
                        $snapshot->execute('DELETE FROM ws_tickets');
                    }
                    (new Audit($snapshot, $this->clock, $this->ids))->record('cli', null, 'database.restored', 'database', null);
                });
                $accounting = $this->verify($snapshot);
                SqliteStore::createExclusiveFile($ready);
                $snapshot->execute('VACUUM INTO ?', [$ready]);
            } finally {
                $snapshot->close();
            }
            $file = @fopen($ready, 'r+b');
            if ($file === false) {
                throw new \RuntimeException('Could not open the recovered SQLite file.');
            }
            try {
                if (!fsync($file)) {
                    throw new \RuntimeException('Could not flush the recovered SQLite file.');
                }
            } finally {
                fclose($file);
            }
            $this->publish($ready, $target);
            return ['format' => 1, 'key_id' => $this->keyId, 'accounting' => $accounting, 'authorizations_revoked' => true];
        });
    }

    private function verify(SqliteStore $database, bool $verifySchema = true): array
    {
        if ($verifySchema) {
            (new MigrationRunner($database, $this->migrations, $this->clock))->verify();
        }
        if ($database->all('PRAGMA integrity_check') !== [['integrity_check' => 'ok']]
            || $database->all('PRAGMA foreign_key_check') !== []) {
            throw new \RuntimeException('SQLite integrity or foreign key verification failed.');
        }
        return (new FundsService($database, $this->ids, new Audit($database, $this->clock, $this->ids)))->verifyAccounting();
    }

    private function newTarget(string $path): string
    {
        $path = RuntimePaths::outsidePublic($path);
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (file_exists($path . $suffix) || is_link($path . $suffix)) {
                throw new \RuntimeException('The destination or a SQLite sidecar already exists.');
            }
        }
        return $path;
    }

    private function inScratch(string $target, callable $operation): array
    {
        $directory = dirname($target) . DIRECTORY_SEPARATOR . '.metpoker-backup-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new \RuntimeException('Could not create a private backup work directory.');
        }
        $raw = $directory . DIRECTORY_SEPARATOR . 'snapshot.sqlite';
        $ready = $directory . DIRECTORY_SEPARATOR . 'ready';
        try {
            return $operation($raw, $ready);
        } finally {
            foreach ([$raw, $ready] as $file) {
                foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                    if (is_file($file . $suffix) && !@unlink($file . $suffix)) {
                        throw new \RuntimeException('Could not clear a private backup work file.');
                    }
                }
            }
            if (!@rmdir($directory)) {
                throw new \RuntimeException('Could not clear the private backup work directory.');
            }
        }
    }

    private function publish(string $ready, string $target): void
    {
        // Same-directory hard-link publication makes the verified file visible without overwriting an existing target.
        if (!@link($ready, $this->newTarget($target))) {
            throw new \RuntimeException('Could not publish the verified file on the target filesystem.');
        }
    }

    private function transfer(string $source, string $target, callable $operation): void
    {
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Could not open the backup input.');
        }
        try {
            SqliteStore::createExclusiveFile($target);
            $output = @fopen($target, 'r+b');
            if ($output === false) {
                throw new \RuntimeException('Could not open the private backup output.');
            }
            try {
                $operation($input, $output);
                if (!fflush($output) || !fsync($output)) {
                    throw new \RuntimeException('Could not flush the private backup output.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($input);
        }
    }

    private function encrypt($input, $output): void
    {
        $metadata = json_encode(['format' => 1, 'key_id' => $this->keyId], JSON_THROW_ON_ERROR);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
        self::write($output, self::MAGIC . pack('N', strlen($metadata)) . $metadata . $header);
        while (!feof($input)) {
            $data = fread($input, self::CHUNK);
            if ($data === false || ($data === '' && !feof($input))) {
                throw new \RuntimeException('Could not read the consistent SQLite snapshot.');
            }
            if ($data !== '') {
                $frame = sodium_crypto_secretstream_xchacha20poly1305_push($state, $data, $metadata);
                self::write($output, pack('N', strlen($frame)) . $frame);
            }
        }
        $final = sodium_crypto_secretstream_xchacha20poly1305_push(
            $state, '', $metadata, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL,
        );
        self::write($output, pack('N', strlen($final)) . $final);
    }

    private function decrypt($input, $output): void
    {
        if (self::read($input, strlen(self::MAGIC)) !== self::MAGIC) {
            throw new \RuntimeException('Unknown backup format.');
        }
        $size = self::readLength($input, 1, 128);
        $metadata = self::read($input, $size);
        if (json_decode($metadata, true, 4, JSON_THROW_ON_ERROR) !== ['format' => 1, 'key_id' => $this->keyId]) {
            throw new \RuntimeException('Backup format or key ID does not match.');
        }
        $header = self::read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key);
        if ($state === false) {
            throw new \RuntimeException('Backup encryption header is invalid.');
        }
        $overhead = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;
        while (true) {
            $size = self::readLength($input, $overhead, self::CHUNK + $overhead);
            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, self::read($input, $size), $metadata);
            if ($result === false) {
                throw new \RuntimeException('Backup authentication failed.');
            }
            [$data, $tag] = $result;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL && $data === ''
                && fread($input, 1) === '' && feof($input)) {
                return;
            }
            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $data === '') {
                throw new \RuntimeException('Invalid backup frame.');
            }
            self::write($output, $data);
        }
    }

    private static function readLength($input, int $min, int $max): int
    {
        $length = unpack('Nlength', self::read($input, 4))['length'];
        if ($length < $min || $length > $max) {
            throw new \RuntimeException('Invalid backup frame length.');
        }
        return $length;
    }

    private static function read($input, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($input, $length - strlen($data));
            if ($part === false || $part === '') {
                throw new \RuntimeException('The encrypted backup ended unexpectedly.');
            }
            $data .= $part;
        }
        return $data;
    }

    private static function write($output, string $data): void
    {
        while ($data !== '') {
            $written = fwrite($output, $data);
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Could not write the private backup output.');
            }
            $data = substr($data, $written);
        }
    }
}
