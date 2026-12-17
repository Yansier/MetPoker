<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\IdentityClock;
use MetPoker\Tests\Support\IdentityFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('database')]
final class IdentityServiceTest extends TestCase
{
    private SqliteStore $store;
    private IdentityClock $clock;
    private IdentityFixture $fixture;
    private string $path;

    protected function setUp(): void
    {
        $this->store = SqliteStore::temporary(sys_get_temp_dir());
        $this->path = $this->store->path;
        $this->clock = new IdentityClock();
        (new MigrationRunner($this->store, dirname(__DIR__, 3) . '/database/migrations', $this->clock))->migrate();
        $this->fixture = new IdentityFixture($this->store, $this->clock);
    }

    protected function tearDown(): void
    {
        if (!isset($this->path)) {
            return;
        }
        $this->store->close();
        unset($this->fixture, $this->store);
        foreach ([$this->path . '-wal', $this->path . '-shm', $this->path] as $file) {
            // SQLite can remove the sidecars on last close while PHP retains an earlier stat result.
            clearstatcache(true, $file);
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testIdentityTypesAndGuestCannotOwnWallet(): void
    {
        $admin = $this->admin();
        self::assertSame('human', $this->store->one('SELECT kind FROM players WHERE id=?', [$admin->playerId])['kind']);
        $this->assertSqlRejected(fn () => $this->store->execute(
            "INSERT INTO players(id,kind,display_name,created_at,updated_at) VALUES ('orphan','human','No account',0,0)",
        ));
        $this->assertSqlRejected(fn () => $this->store->execute(
            "INSERT INTO players(id,kind,account_id,display_name,created_at,updated_at) VALUES ('bot_account','bot',?,'Bot',0,0)",
            [$admin->accountId],
        ));
        $this->store->execute("INSERT INTO players(id,kind,display_name,created_at,updated_at) VALUES ('example_bot','bot','Bot',0,0)");
        $this->assertError('AUTH_INVALID_CREDENTIALS', fn () => $this->fixture->auth->prepareLogin('example_bot', self::password('bot')));

        $guest = $this->fixture->auth->createGuest('练习客人');
        $principal = $this->fixture->auth->principal(null, $guest['token']);
        self::assertSame('guest', $principal?->kind);
        self::assertNull($principal?->accountId);
        self::assertSame($guest['guest']['guest_player_id'], $principal?->playerId);
        $this->assertError('AUTH_REQUIRED', fn () => $this->fixture->identity->ownProfile($principal));
        $this->assertSqlRejected(fn () => $this->store->execute(
            'INSERT INTO wallets(player_id,balance,version,updated_at) VALUES (?,100,1,0)',
            [$principal->playerId],
        ));
        self::assertSame(1, $this->rowCount('wallets'));
        $this->store->execute("UPDATE system_settings SET value_json='false' WHERE key='guests_enabled'");
        self::assertNull($this->fixture->auth->principal(null, $guest['token']));
        $this->assertError('GUESTS_DISABLED', fn () => $this->fixture->auth->createGuest('Fresh guest'));
    }

    public function testRegistrationAndInvitationLifecycleIsAtomic(): void
    {
        $admin = $this->admin();
        $this->assertError('REGISTRATION_CLOSED', fn () => $this->fixture->identity->prepareRegistration('closed', 'Closed', self::password('closed')));

        $invite = $this->fixture->identity->issueInvitation($admin);
        $metadata = $this->fixture->identity->invitations($admin)['items'][0];
        self::assertArrayNotHasKey('invitation_code', $metadata);
        self::assertArrayNotHasKey('code_hash', $metadata);
        self::assertSame(604_800, $metadata['expires_at'] - $metadata['created_at']);

        $this->assertError('USERNAME_TAKEN',
            fn () => ($this->fixture->identity->prepareRegistration('ROOT_ADMIN', 'Duplicate', self::password('duplicate'), $invite['invitation_code']))());
        self::assertSame(0, $this->store->one('SELECT used_count FROM invitations WHERE id=?', [$invite['id']])['used_count']);

        $this->store->script(
            "CREATE TEMP TRIGGER fixture_fails AFTER INSERT ON ledger_transactions WHEN NEW.business_type = 'INITIAL_GRANT'
             BEGIN SELECT RAISE(ABORT,'fixture ledger failure'); END",
        );
        $this->assertSqlRejected(
            fn () => ($this->fixture->identity->prepareRegistration('failed', 'Rolled back', self::password('failed'), $invite['invitation_code']))(),
        );
        $this->store->script('DROP TRIGGER fixture_fails');
        self::assertSame(0, $this->store->one('SELECT used_count FROM invitations WHERE id=?', [$invite['id']])['used_count']);
        foreach (['accounts', 'players', 'wallets', 'ledger_transactions', 'player_stats'] as $table) {
            self::assertSame(1, $this->rowCount($table), $table);
        }

        $user = ($this->fixture->identity->prepareRegistration('Alice_A', '朋友', self::password('alice'), $invite['invitation_code']))();
        self::assertSame('alice_a', $user['username']);
        self::assertSame(100_000, $this->store->one('SELECT balance FROM wallets WHERE player_id=?', [$user['player_id']])['balance']);
        self::assertSame(2, $this->rowCount('ledger_transactions'));
        self::assertSame(1, $this->store->one('SELECT used_count FROM invitations WHERE id=?', [$invite['id']])['used_count']);
        $this->assertError('INVALID_INVITATION',
            fn () => ($this->fixture->identity->prepareRegistration('other', 'Other', self::password('other'), $invite['invitation_code']))());

        $revoked = $this->fixture->identity->issueInvitation($admin);
        self::assertSame($this->clock->now(), $this->fixture->identity->revokeInvitation($admin, $revoked['id'])['revoked_at']);
        $this->assertError('INVALID_INVITATION',
            fn () => ($this->fixture->identity->prepareRegistration('revoked', 'Old invite', self::password('revoked'), $revoked['invitation_code']))());
        $expired = $this->fixture->identity->issueInvitation($admin);
        $this->clock->seconds = $expired['expires_at'];
        $this->assertError('INVALID_INVITATION',
            fn () => ($this->fixture->identity->prepareRegistration('expired', 'Expired', self::password('expired'), $expired['invitation_code']))());
        $this->store->execute("UPDATE system_settings SET value_json='true' WHERE key='registration_open'");
        $this->store->execute("UPDATE system_settings SET value_json='12345' WHERE key='initial_chips'");
        $public = ($this->fixture->identity->prepareRegistration('public', 'Public', self::password('public')))();
        self::assertSame(12_345, $this->store->one('SELECT balance FROM wallets WHERE player_id=?', [$public['player_id']])['balance']);
    }

    public function testResetExchangeAndUStateAreRevokedOnResetAndChange(): void
    {
        $admin = $this->admin();
        $created = $this->fixture->identity->prepareAdminAccount($admin, 'secondary', 'Second admin', 'admin')();
        self::assertArrayNotHasKey('password', $created);
        self::assertTrue($created['account']['must_change_password']);
        $first = $this->fixture->auth->exchangeReset($created['reset_credential']);
        $restricted = $this->fixture->auth->principal($first['token']);
        self::assertSame('restricted', $restricted?->kind);
        self::assertSame($created['expires_at'], $first['expires_at']);
        self::assertSame(['account_id', 'username', 'must_change_password'], array_keys($this->fixture->auth->me($restricted)));
        $this->assertError('INVALID_RESET_CREDENTIAL', fn () => $this->fixture->auth->exchangeReset($created['reset_credential']));
        $this->assertError('PASSWORD_CHANGE_REQUIRED', fn () => $this->fixture->auth->sessions($restricted));
        $this->assertError('PASSWORD_CHANGE_REQUIRED', fn () => $this->fixture->auth->assertAdmin($restricted));
        $this->assertError('INVALID_PASSWORD', fn () => $this->fixture->auth->prepareChangePassword($restricted, null, 'short'));
        self::assertSame('restricted', $this->fixture->auth->principal($first['token'])?->kind);

        $reset = $this->fixture->identity->issueReset($admin, $restricted->accountId, 'New reset revokes old grant');
        self::assertNull($this->fixture->auth->principal($first['token']));
        $second = $this->fixture->auth->exchangeReset($reset['reset_credential']);
        $newRestricted = $this->fixture->auth->principal($second['token']);
        $success = $this->fixture->auth->prepareChangePassword($newRestricted, null, self::password('changed'))();
        self::assertNull($this->fixture->auth->principal($second['token']));
        self::assertNotSame($second['token'], $success['token']);
        $full = $this->fixture->auth->principal($success['token']);
        self::assertSame('authenticated', $full?->kind);
        self::assertFalse($this->fixture->auth->me($full)['must_change_password']);
        $this->assertError('REAUTHENTICATION_REQUIRED', fn () => $this->fixture->auth->assertAdmin($full));
        $reauth = $this->fixture->auth->prepareReauthenticate($full, self::password('changed'))();
        self::assertSame($success['expires_at'], $reauth['expires_at']);
        self::assertNull($this->fixture->auth->principal($success['token']));
        $this->fixture->auth->assertAdmin($this->fixture->auth->principal($reauth['token']));

        $third = $this->fixture->identity->issueReset($admin, $restricted->accountId, 'Expiry boundary');
        $this->clock->seconds = $third['expires_at'];
        $this->assertError('INVALID_RESET_CREDENTIAL', fn () => $this->fixture->auth->exchangeReset($third['reset_credential']));
    }

    public function testSessionRotationOwnershipStatusAndAdminFreshness(): void
    {
        $admin = $this->admin();
        $invite = $this->fixture->identity->issueInvitation($admin);
        $user = ($this->fixture->identity->prepareRegistration('alice', 'Alice', self::password('alice'), $invite['invitation_code']))();
        $loginOne = $this->fixture->auth->prepareLogin('ALICE', self::password('alice'))();
        $alice = $this->fixture->auth->principal($loginOne['token']);
        $loginTwo = $this->fixture->auth->prepareLogin('alice', self::password('alice'), $alice)();
        self::assertNull($this->fixture->auth->principal($loginOne['token']));
        $alice = $this->fixture->auth->principal($loginTwo['token']);
        $this->assertError('RESOURCE_NOT_FOUND', fn () => $this->fixture->auth->revokeSession($alice, $admin->sessionId));
        $forged = new Principal($alice->kind, $alice->sessionId, $alice->principalId, $alice->accountId, $alice->playerId, 'admin',
            $alice->csrfHash, $alice->reauthenticatedAt, $alice->expiresAt);
        $this->assertError('FORBIDDEN', fn () => $this->fixture->identity->accounts($forged));
        self::assertSame('Alice variation', $this->fixture->identity->updateNickname($alice, 'Alice variation')['display_name']);
        self::assertSame($alice->playerId, $this->fixture->identity->publicProfile($alice->playerId)['player_id']);
        $otherDevice = $this->fixture->auth->prepareLogin('alice', self::password('alice'))();
        $otherSession = $this->fixture->auth->principal($otherDevice['token']);
        self::assertCount(2, $this->fixture->auth->sessions($alice));
        $this->fixture->auth->revokeSession($alice, $otherSession->sessionId);
        self::assertNull($this->fixture->auth->principal($otherDevice['token']));
        $this->fixture->identity->setAccountStatus($admin, $alice->accountId, 'disabled', 'Fixture status test');
        self::assertNull($this->fixture->auth->principal($loginTwo['token']));
        $this->assertError('AUTH_INVALID_CREDENTIALS', fn () => $this->fixture->auth->prepareLogin('alice', self::password('alice')));
        $this->fixture->identity->setAccountStatus($admin, $alice->accountId, 'active', 'Restore active status');
        self::assertNull($this->fixture->auth->principal($loginTwo['token']));

        $key = $this->fixture->auth->prepareLogin('alice', self::password('alice'))();
        $nowAlice = $this->fixture->auth->principal($key['token']);
        $this->fixture->auth->logout($nowAlice);
        self::assertNull($this->fixture->auth->principal($key['token']));
        self::assertSame(100_000, $this->store->one('SELECT balance FROM wallets WHERE player_id=?', [$user['player_id']])['balance']);

        $this->clock->seconds += 900;
        $this->assertError('REAUTHENTICATION_REQUIRED', fn () => $this->fixture->identity->accounts($admin));
        $fresh = $this->fixture->auth->prepareReauthenticate($admin, self::password('admin'))();
        $freshAdmin = $this->fixture->auth->principal($fresh['token']);
        self::assertCount(2, $this->fixture->identity->accounts($freshAdmin)['items']);
        $this->clock->seconds += 86_400;
        self::assertNull($this->fixture->auth->principal($fresh['token']));
    }

    public function testRawSecretsNeverAppearInStorageAndLimitsPersistAcrossConnections(): void
    {
        $admin = $this->admin();
        $anonymous = $this->fixture->auth->bootstrap();
        $preauth = $this->fixture->auth->anonymous($anonymous['token']);
        $this->fixture->auth->assertCsrf($preauth, $anonymous['csrf_token'], $anonymous['csrf_token']);
        $other = $this->fixture->auth->bootstrap();
        $this->assertError('CSRF_INVALID',
            fn () => $this->fixture->auth->assertCsrf($preauth, $other['csrf_token'], $other['csrf_token']));
        $this->assertError('CSRF_INVALID',
            fn () => $this->fixture->auth->assertCsrf($preauth, $anonymous['csrf_token'], $other['csrf_token']));
        self::assertNotSame($preauth->principalId, $this->fixture->auth->anonymous($other['token'])?->principalId);
        self::assertSame($anonymous, $this->fixture->auth->bootstrap($anonymous['token']));

        $issued = $this->fixture->identity->issueInvitation($admin);
        $activation = $this->fixture->identity->prepareAdminAccount($admin, 'safe_account', 'Safe account', 'player')();
        $session = $this->fixture->auth->exchangeReset($activation['reset_credential']);
        $limitKey = 'synthetic loopback identifier';
        $this->fixture->rateLimiter->consume('fixture', $limitKey, 2, 60);
        $independent = new IdentityFixture(SqliteStore::open($this->path), $this->clock);
        $independent->rateLimiter->consume('fixture', $limitKey, 2, 60);
        $this->assertError('RATE_LIMITED', fn () => $this->fixture->rateLimiter->consume('fixture', $limitKey, 2, 60));
        $this->clock->seconds += 60;
        $independent->rateLimiter->consume('fixture', $limitKey, 2, 60);

        $database = file_get_contents($this->path);
        if (is_file($this->path . '-wal')) {
            $database .= file_get_contents($this->path . '-wal');
        }
        foreach ([self::password('admin'), $anonymous['token'], $anonymous['csrf_token'], $issued['invitation_code'],
            $activation['reset_credential'], $session['token'], $session['csrf_token'], $limitKey] as $raw) {
            self::assertFalse(str_contains($database, $raw), 'A clear secret was found in database pages.');
        }
    }

    public function testNativeRehashAndNormalPasswordChangeThenAuditedCliRecovery(): void
    {
        $admin = $this->admin();
        $legacy = password_hash(self::password('admin'), PASSWORD_BCRYPT, ['cost' => 4]);
        $this->store->execute('UPDATE accounts SET password_hash=? WHERE id=?', [$legacy, $admin->accountId]);
        $login = $this->fixture->auth->prepareLogin('ROOT_ADMIN', self::password('admin'))();
        $replacement = $this->store->one('SELECT password_hash FROM accounts WHERE id=?', [$admin->accountId])['password_hash'];
        self::assertNotSame($legacy, $replacement);
        self::assertTrue(password_verify(self::password('admin'), $replacement));

        $used = $this->fixture->auth->principal($login['token']);
        $this->assertError('INVALID_PASSWORD',
            fn () => $this->fixture->auth->prepareChangePassword($used, self::password('admin'), str_repeat('a', 73)));
        $this->assertError('AUTH_INVALID_CREDENTIALS',
            fn () => $this->fixture->auth->prepareChangePassword($used, self::password('wrong'), self::password('new')));
        $success = $this->fixture->auth->prepareChangePassword($used, self::password('admin'), self::password('new'))();
        self::assertNull($this->fixture->auth->principal($login['token']));
        $this->assertError('AUTH_REQUIRED', fn () => $this->fixture->auth->sessions($admin));
        $this->assertError('AUTH_INVALID_CREDENTIALS',
            fn () => $this->fixture->auth->prepareLogin('root_admin', self::password('admin')));

        $recover = $this->fixture->identity->recoverAccount('ROOT_ADMIN', 'Local operator account recovery');
        self::assertArrayNotHasKey('password', $recover);
        self::assertNull($this->fixture->auth->principal($success['token']));
        $restricted = $this->fixture->auth->exchangeReset($recover['reset_credential']);
        self::assertTrue($restricted['account']['must_change_password']);
        $audit = $this->store->one("SELECT actor_kind,actor_account_id,summary_json FROM admin_audit_logs WHERE action='password_reset_issued'");
        self::assertSame('cli', $audit['actor_kind']);
        self::assertNull($audit['actor_account_id']);
        self::assertFalse(str_contains($audit['summary_json'], $recover['reset_credential']));
        self::assertSame(100_000, $this->store->one('SELECT balance FROM wallets WHERE player_id=?', [$admin->playerId])['balance']);
        self::assertSame(1, $this->rowCount('ledger_transactions'));
    }

    public function testLegacyMultibytePasswordCanStillLogInReauthenticateAndRehash(): void
    {
        $admin = $this->admin();
        $password = str_repeat('密', 4); // Four code points, accepted by the original 12-byte minimum.
        $legacy = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->store->execute('UPDATE accounts SET password_hash=? WHERE id=?', [$legacy, $admin->accountId]);
        $login = $this->fixture->auth->prepareLogin('root_admin', $password)();
        $replacement = $this->store->one('SELECT password_hash FROM accounts WHERE id=?', [$admin->accountId])['password_hash'];
        self::assertNotSame($legacy, $replacement);
        self::assertTrue(password_verify($password, $replacement));

        $this->store->execute('UPDATE accounts SET password_hash=? WHERE id=?', [$legacy, $admin->accountId]);
        $prior = $this->fixture->auth->principal($login['token']);
        $fresh = $this->fixture->auth->prepareReauthenticate($prior, $password)();
        self::assertNull($this->fixture->auth->principal($login['token']));
        $this->fixture->auth->assertAdmin($this->fixture->auth->principal($fresh['token']));
        $replacement = $this->store->one('SELECT password_hash FROM accounts WHERE id=?', [$admin->accountId])['password_hash'];
        self::assertNotSame($legacy, $replacement);
        self::assertTrue(password_verify($password, $replacement));
    }

    public function testTwoIndependentProcessesRaceForTheSameInvitation(): void
    {
        $invite = $this->fixture->identity->issueInvitation($this->admin());
        $results = $this->race('register', $invite['invitation_code']);
        sort($results);
        self::assertSame(['INVALID_INVITATION', 'ok'], $results);
        self::assertSame(1, $this->store->one('SELECT used_count FROM invitations WHERE id=?', [$invite['id']])['used_count']);
        foreach (['accounts', 'players', 'wallets', 'ledger_transactions', 'player_stats'] as $table) {
            self::assertSame(2, $this->rowCount($table), $table);
        }
    }

    public function testResetExchangeAndPasswordChangesAreSingleWinnerUnderConcurrency(): void
    {
        $admin = $this->admin();
        $initial = $this->fixture->identity->prepareAdminAccount($admin, 'race_reset', 'Reset', 'player')();
        $results = $this->race('exchange', $initial['reset_credential']);
        sort($results);
        self::assertSame(['INVALID_RESET_CREDENTIAL', 'ok'], $results);
        self::assertSame(1, $this->rowCount('reset_authorizations'));

        $reset = $this->fixture->identity->issueReset($admin, $initial['account']['account_id'], 'Concurrent change');
        $session = $this->fixture->auth->exchangeReset($reset['reset_credential']);
        $changes = $this->race('change', $session['token']);
        self::assertCount(1, array_filter($changes, static fn (string $value): bool => $value === 'ok'));
        self::assertContains('AUTH_REQUIRED', $changes);
        self::assertNull($this->fixture->auth->principal($session['token']));
        $winner = array_search('ok', $changes, true);
        $password = self::password('worker' . $winner);
        $issued = $this->fixture->auth->prepareLogin('race_reset', $password)();
        self::assertSame('authenticated', $this->fixture->auth->principal($issued['token'])?->kind);
        self::assertSame(1, $this->store->one('SELECT count(*) AS n FROM reset_authorizations WHERE consumed_at IS NOT NULL')['n']);
    }

    #[DataProvider('adminDisableRaceCases')]
    public function testIndependentProcessesKeepAnAuthorizedAdminDuringConcurrentDisables(bool $targetSelf, string $rejection): void
    {
        $original = $this->admin();
        $second = $this->fixture->identity->prepareAdminAccount($original, 'other_admin', 'Other admin', 'admin')();
        $secondRestricted = $this->fixture->auth->exchangeReset($second['reset_credential']);
        $restricted = $this->fixture->auth->principal($secondRestricted['token']);
        self::assertNotNull($restricted);
        $this->fixture->auth->prepareChangePassword($restricted, null, self::password('second_admin'))();
        $firstLogin = $this->fixture->auth->prepareLogin('root_admin', self::password('admin'), $original)();
        $secondLogin = $this->fixture->auth->prepareLogin('other_admin', self::password('second_admin'))();
        $tokens = [$firstLogin['token'], $secondLogin['token']];
        $accounts = [$original->accountId, $second['account']['account_id']];
        $results = $this->race('disable', $tokens, $targetSelf ? $accounts : array_reverse($accounts));
        sort($results);

        $active = $this->store->one("SELECT count(*) AS n FROM accounts WHERE role='admin' AND status='active'")['n'];
        self::assertSame([$rejection, 'ok'], $results, 'Active administrators after two independent writers: ' . $active);
        self::assertSame(1, $active);
        self::assertSame(1, $this->store->one("SELECT count(*) AS n FROM admin_audit_logs WHERE action='account_status_changed'")['n']);
        $remaining = array_values(array_filter(array_map($this->fixture->auth->principal(...), $tokens)));
        self::assertCount(1, $remaining);
        $this->fixture->auth->assertAdmin($remaining[0]);
    }

    public static function adminDisableRaceCases(): array
    {
        return [
            'each attempts to disable their own account' => [true, 'LAST_ACTIVE_ADMIN'],
            'each attempts to disable the other account' => [false, 'AUTH_REQUIRED'],
        ];
    }

    public function testAdminCanCompleteRecoveryThroughTheExistingCliCommand(): void
    {
        $key = random_bytes(32);
        $services = new Services($this->store, $key);
        $previous = bin2hex(random_bytes(3));
        $keyFile = tempnam(sys_get_temp_dir(), 'metpoker-cli-test-key-');
        self::assertIsString($keyFile);
        try {
            self::assertSame(64, file_put_contents($keyFile, bin2hex($key)));
            chmod($keyFile, 0600);
            $command = function (array $args, #[\SensitiveParameter] string $input = '') use ($keyFile): array {
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__, 2) . '/bin/metpoker.php', ...$args],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    env_vars: [...getenv(), 'METPOKER_DB' => $this->path, 'METPOKER_KEY_FILE' => $keyFile, 'METPOKER_KEY_ID' => 'fixture'],
                    options: ['bypass_shell' => true],
                );
                self::assertIsResource($process);
                fwrite($pipes[0], $input);
                fclose($pipes[0]);
                try {
                    $output = stream_get_contents($pipes[1]);
                    $errors = stream_get_contents($pipes[2]);
                } finally {
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    $exit = proc_close($process);
                }
                return [$exit, $output, $errors];
            };
            $create = ['admin:create', 'cli_admin', 'CLI admin'];
            [$exit, , $errors] = $command($create, str_repeat('密', 5) . PHP_EOL);
            self::assertSame(1, $exit);
            self::assertSame('INVALID_PASSWORD', trim($errors));
            self::assertSame(0, $this->rowCount('accounts'));
            [$exit, $output, $errors] = $command($create, $previous . PHP_EOL);
            self::assertSame(0, $exit, (string) $errors);
            self::assertTrue(json_decode($output, true, 16, JSON_THROW_ON_ERROR)['created']);
            $priorSession = $services->auth->prepareLogin('cli_admin', $previous)();
            [$exit, $output, $errors] = $command(['admin:recover', 'cli_admin', 'Fixture recovery']);
            self::assertSame(0, $exit, (string) $errors);
            $result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
            self::assertIsString($result['reset_credential']);
            self::assertNull($services->auth->principal($priorSession['token']));
            $receipt = $services->auth->exchangeReset($result['reset_credential']);
            $limited = $services->auth->principal($receipt['token']);
            self::assertSame('restricted', $limited?->kind);
            $replacement = str_repeat('新', 6);
            $this->assertError('INVALID_PASSWORD', fn () => $services->auth->prepareChangePassword($limited, null, str_repeat('新', 5)));
            $services->auth->prepareChangePassword($limited, null, $replacement)();
            $fresh = $services->auth->prepareLogin('cli_admin', $replacement)();
            $operator = $services->auth->principal($fresh['token']);
            self::assertSame('authenticated', $operator?->kind);
            $services->auth->assertAdmin($operator);
            $refreshed = $services->auth->prepareReauthenticate($operator, $replacement)();
            $services->auth->assertAdmin($services->auth->principal($refreshed['token']));
        } finally {
            unlink($keyFile);
        }
    }

    /** @param string|list<string> $secret @param list<string> $targets @return list<string> */
    private function race(string $operation, #[\SensitiveParameter] string|array $secret, array $targets = []): array
    {
        $children = [];
        try {
            foreach ([0, 1] as $worker) {
                $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/identity-race-worker.php'], [
                    0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
                ], $pipes, options: ['bypass_shell' => true]);
                self::assertIsResource($process);
                $children[] = [$process, $pipes];
                fwrite($pipes[0], json_encode([
                    'path' => $this->path, 'time' => $this->clock->now(), 'operation' => $operation,
                    'username' => 'race_' . $worker, 'password' => self::password('worker' . $worker),
                    'secret' => is_array($secret) ? $secret[$worker] : $secret, 'target' => $targets[$worker] ?? null,
                ], JSON_THROW_ON_ERROR) . PHP_EOL);
                fflush($pipes[0]);
            }
            foreach ($children as [, $pipes]) {
                self::assertSame('ready', trim((string) fgets($pipes[1])));
            }
            foreach ($children as [, $pipes]) {
                fwrite($pipes[0], 'continue' . PHP_EOL);
                fflush($pipes[0]);
            }
            return array_map(static fn (array $child): string => trim((string) fgets($child[1][1])), $children);
        } finally {
            foreach ($children as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }
    }

    private function admin(): Principal
    {
        $first = $this->fixture->identity->bootstrapAdmin('root_admin', 'Synthetic admin', self::password('admin'));
        self::assertTrue($first['created']);
        $same = $this->fixture->identity->bootstrapAdmin('root_admin', 'Synthetic admin', self::password('other'));
        self::assertFalse($same['created']);
        self::assertSame($first['account_id'], $same['account_id']);
        $result = $this->fixture->auth->prepareLogin('root_admin', self::password('admin'))();
        $principal = $this->fixture->auth->principal($result['token']);
        self::assertNotNull($principal);
        return $principal;
    }

    private static function password(string $fixtureName): string
    {
        return 'Synthetic credential for ' . $fixtureName . '!';
    }

    private function rowCount(string $table): int
    {
        return $this->store->one('SELECT count(*) AS n FROM ' . $table)['n'];
    }

    private function assertError(string $code, callable $action): void
    {
        try {
            $action();
            self::fail('Expected ' . $code);
        } catch (ApplicationError $error) {
            self::assertSame($code, $error->errorCode);
        }
    }

    private function assertSqlRejected(callable $action): void
    {
        try {
            $action();
            self::fail('Expected an enforced database constraint.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
    }
}
