<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;

final class AuthService
{
    public const SESSION_TTL = 604_800;
    public const PREAUTH_TTL = 3_600;
    public const GUEST_TTL = 86_400;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly Security $security,
        private readonly Audit $audit,
    ) {
    }

    public function bootstrap(#[\SensitiveParameter] ?string $preauthToken = null): array
    {
        $old = $this->anonymous($preauthToken);
        if ($old !== null) {
            return ['token' => $preauthToken, 'csrf_token' => $this->csrfForToken($preauthToken), 'expires_at' => $old->expiresAt];
        }
        return $this->store->write(function (): array {
            $now = $this->clock->now();
            $token = $this->security->token();
            $csrf = $this->security->csrfForToken($token);
            $expires = $now + self::PREAUTH_TTL;
            $this->store->execute(
                'INSERT INTO preauth_sessions(id,token_hash,csrf_hash,created_at,expires_at) VALUES (?,?,?,?,?)',
                [$this->ids->newId('pre'), $this->security->digest('preauth', $token), $this->security->digest('csrf', $csrf), $now, $expires],
            );
            return ['token' => $token, 'csrf_token' => $csrf, 'expires_at' => $expires];
        });
    }

    public function principal(
        #[\SensitiveParameter] ?string $sessionToken = null,
        #[\SensitiveParameter] ?string $guestToken = null,
        #[\SensitiveParameter] ?string $preauthToken = null,
        bool $touchSession = true,
    ): ?Principal {
        return $this->session($sessionToken, $touchSession) ?? $this->guest($guestToken) ?? $this->anonymous($preauthToken);
    }

    public function anonymous(#[\SensitiveParameter] ?string $preauthToken): ?Principal
    {
        if (!$this->security->isToken($preauthToken)) {
            return null;
        }
        $row = $this->store->one(
            'SELECT id,csrf_hash,expires_at FROM preauth_sessions WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > ?',
            [$this->security->digest('preauth', $preauthToken), $this->clock->now()],
        );
        if ($row === null) {
            return null;
        }
        return new Principal('anonymous', $row['id'], 'preauth:' . $row['id'], null, null, null, $row['csrf_hash'], null, $row['expires_at']);
    }

    public function csrfForToken(#[\SensitiveParameter] string $token): string
    {
        return $this->security->csrfForToken($token);
    }

    public function assertCsrf(
        Principal $principal,
        #[\SensitiveParameter] string $cookieCsrf,
        #[\SensitiveParameter] string $headerCsrf,
    ): void {
        if (strlen($cookieCsrf) !== 64 || strlen($headerCsrf) !== 64 || !hash_equals($cookieCsrf, $headerCsrf)
            || !hash_equals($principal->csrfHash, $this->security->digest('csrf', $headerCsrf))) {
            throw new ApplicationError('CSRF_INVALID', 403);
        }
    }

    public function assertAuthenticated(Principal $principal, bool $allowRestricted = false): void
    {
        IdentityRows::requireSession($this->store, $principal, $this->clock->now(), $allowRestricted);
    }

    public function assertAdmin(Principal $principal): void
    {
        IdentityRows::requireAdmin($this->store, $principal, $this->clock->now());
    }

    public function assertOwnSession(Principal $principal, string $id): void
    {
        $account = IdentityRows::requireSession($this->store, $principal, $this->clock->now());
        if ($this->store->one("SELECT id FROM sessions WHERE id = ? AND account_id = ? AND kind = 'P'", [$id, $account['account_id']]) === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
    }

    public function prepareLogin(
        string $username,
        #[\SensitiveParameter] string $password,
        ?Principal $current = null,
    ): \Closure {
        try {
            $username = IdentityInput::username($username);
        } catch (ApplicationError) {
            $this->security->passwordMatches($password, null);
            throw self::invalidCredentials();
        }
        $account = $this->store->one(IdentityRows::ACCOUNT_SELECT . ' WHERE a.username = ?', [$username]);
        if (!$this->security->passwordMatches($password, $account['password_hash'] ?? null) || $account === null
            || $account['status'] !== 'active' || $account['must_change_password'] !== 0) {
            throw self::invalidCredentials();
        }
        $replacement = $this->security->needsRehash($account['password_hash']) ? $this->security->passwordHash($password) : null;
        return fn (): array => $this->store->write(function () use ($account, $replacement, $current): array {
            $fresh = $this->store->one(IdentityRows::ACCOUNT_SELECT . ' WHERE a.id = ?', [$account['account_id']]);
            if (!self::unchangedCredential($account, $fresh) || $fresh['must_change_password'] !== 0) {
                throw self::invalidCredentials();
            }
            $now = $this->clock->now();
            if ($replacement !== null) {
                $this->store->execute('UPDATE accounts SET password_hash = ?, updated_at = ? WHERE id = ?', [$replacement, $now, $fresh['account_id']]);
            }
            if ($current !== null && $current->accountId !== null) {
                $this->store->execute('UPDATE sessions SET revoked_at = ? WHERE id = ? AND account_id = ? AND revoked_at IS NULL',
                    [$now, $current->sessionId, $current->accountId]);
            }
            return $this->issueSession($fresh, $now, $now + self::SESSION_TTL, $now);
        });
    }

    public function prepareReauthenticate(Principal $principal, #[\SensitiveParameter] string $password): \Closure
    {
        $before = IdentityRows::requireSession($this->store, $principal, $this->clock->now());
        if (!$this->security->passwordMatches($password, $before['password_hash'])) {
            throw self::invalidCredentials();
        }
        $rehash = $this->security->needsRehash($before['password_hash']) ? $this->security->passwordHash($password) : null;
        return fn (): array => $this->store->write(function () use ($principal, $before, $rehash): array {
            $now = $this->clock->now();
            $fresh = IdentityRows::requireSession($this->store, $principal, $now);
            if (!self::unchangedCredential($before, $fresh)) {
                throw self::invalidCredentials();
            }
            if ($rehash !== null) {
                $this->store->execute('UPDATE accounts SET password_hash = ?, updated_at = ? WHERE id = ?', [$rehash, $now, $fresh['account_id']]);
            }
            $this->store->execute('UPDATE sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$now, $principal->sessionId]);
            return $this->issueSession($fresh, $now, $fresh['expires_at'], $now);
        });
    }

    public function prepareChangePassword(
        Principal $principal,
        #[\SensitiveParameter] ?string $currentPassword,
        #[\SensitiveParameter] string $newPassword,
    ): \Closure {
        $before = IdentityRows::requireSession($this->store, $principal, $this->clock->now(), true);
        if ($before['kind'] === 'P' && ($currentPassword === null || !$this->security->passwordMatches($currentPassword, $before['password_hash']))) {
            throw self::invalidCredentials();
        }
        if ($before['kind'] === 'U' && $currentPassword !== null) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'current_password']);
        }
        $replacement = $this->security->passwordHash($newPassword);
        return fn (): array => $this->store->write(function () use ($principal, $before, $replacement): array {
            $now = $this->clock->now();
            $fresh = IdentityRows::requireSession($this->store, $principal, $now, true);
            if (!self::unchangedCredential($before, $fresh)) {
                throw self::invalidCredentials();
            }
            if ($fresh['kind'] === 'U') {
                $changed = $this->store->execute(
                    'UPDATE reset_authorizations SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at > ?',
                    [$now, $fresh['reset_authorization_id'], $now],
                );
                if ($changed !== 1) {
                    throw self::invalidReset();
                }
            }
            $accountId = $fresh['account_id'];
            $this->store->execute(
                'UPDATE accounts SET password_hash = ?,must_change_password = 0,auth_generation = auth_generation + 1,updated_at = ? WHERE id = ?',
                [$replacement, $now, $accountId],
            );
            IdentityRows::revokeAccountSessions($this->store, $accountId, $now);
            $this->audit->record('account', $accountId, 'password_changed', 'account', $accountId, ['method' => $fresh['kind'] === 'U' ? 'reset' : 'current_password']);
            ++$fresh['auth_generation'];
            $fresh['must_change_password'] = 0;
            return $this->issueSession($fresh, $now, $now + self::SESSION_TTL, $fresh['kind'] === 'P' ? $now : null);
        });
    }

    public function exchangeReset(#[\SensitiveParameter] string $credential): array
    {
        if (!$this->security->isToken($credential)) {
            throw self::invalidReset();
        }
        $digest = $this->security->digest('reset', $credential);
        return $this->store->write(function () use ($digest): array {
            $now = $this->clock->now();
            $reset = $this->store->one(
                "SELECT r.id,r.account_id,r.auth_generation,r.expires_at
                 FROM reset_credentials r JOIN accounts a ON a.id = r.account_id AND a.auth_generation = r.auth_generation
                 WHERE r.credential_hash = ? AND r.expires_at > ? AND r.revoked_at IS NULL AND r.consumed_at IS NULL
                    AND a.status = 'active' AND a.must_change_password = 1",
                [$digest, $now],
            );
            if ($reset === null || $this->store->execute(
                'UPDATE reset_credentials SET consumed_at = ? WHERE id = ? AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at > ?',
                [$now, $reset['id'], $now],
            ) !== 1) {
                throw self::invalidReset();
            }
            $account = $this->store->one(IdentityRows::ACCOUNT_SELECT . ' WHERE a.id = ?', [$reset['account_id']]);
            if ($account === null) {
                throw self::invalidReset();
            }
            $authorizationId = $this->ids->newId('reset_auth');
            $this->store->execute(
                'INSERT INTO reset_authorizations(id,credential_id,account_id,auth_generation,issued_at,expires_at) VALUES (?,?,?,?,?,?)',
                [$authorizationId, $reset['id'], $reset['account_id'], $reset['auth_generation'], $now, $reset['expires_at']],
            );
            return $this->issueSession($account, $now, $reset['expires_at'], null, $authorizationId);
        });
    }

    public function me(Principal $principal): array
    {
        $now = $this->clock->now();
        $account = IdentityRows::requireSession($this->store, $principal, $now, true);
        $view = IdentityRows::account($account, $account['kind'] === 'U');
        if ($account['kind'] === 'U') {
            return $view;
        }
        return [...$view, 'session_id' => $account['session_id'], 'recent_auth_seconds' => $account['reauthenticated_at'] === null
            ? 0 : max(0, $account['reauthenticated_at'] + IdentityRows::RECENT - $now)];
    }

    public function sessions(Principal $principal, int $limit = 25, int $offset = 0): array
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ApplicationError('VALIDATION_ERROR', 400);
        }
        $now = $this->clock->now();
        $account = IdentityRows::requireSession($this->store, $principal, $now);
        $rows = $this->store->all(
            "SELECT id,issued_at,last_seen_at,expires_at,reauthenticated_at FROM sessions
             WHERE account_id = ? AND auth_generation = ? AND kind = 'P'
                AND revoked_at IS NULL AND expires_at > ? AND last_seen_at > ?
             ORDER BY issued_at DESC,id DESC LIMIT ? OFFSET ?",
            [$account['account_id'], $account['auth_generation'], $now, $now - IdentityRows::IDLE, $limit, $offset],
        );
        return array_map(static fn (array $row): array => [...$row, 'current' => $row['id'] === $principal->sessionId], $rows);
    }

    public function logout(Principal $principal): void
    {
        $this->store->write(function () use ($principal): void {
            $now = $this->clock->now();
            $active = IdentityRows::requireSession($this->store, $principal, $now, true);
            $this->store->execute('UPDATE sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$now, $principal->sessionId]);
            if ($active['reset_authorization_id'] !== null) {
                $this->store->execute('UPDATE reset_authorizations SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL',
                    [$now, $active['reset_authorization_id']]);
            }
        });
    }

    public function revokeSession(Principal $principal, string $id): void
    {
        $this->store->write(function () use ($principal, $id): void {
            $this->assertOwnSession($principal, $id);
            $this->store->execute('UPDATE sessions SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$this->clock->now(), $id]);
        });
    }

    public function createGuest(string $nickname): array
    {
        $name = IdentityInput::nickname($nickname);
        return $this->store->write(function () use ($name): array {
            if (IdentityRows::setting($this->store, 'guests_enabled', true) !== true) {
                throw new ApplicationError('GUESTS_DISABLED', 403);
            }
            $token = $this->security->token();
            $csrf = $this->security->csrfForToken($token);
            $now = $this->clock->now();
            $expires = $now + self::GUEST_TTL;
            $sessionId = $this->ids->newId('guest');
            $playerId = $this->ids->newId('gp');
            $this->store->execute('INSERT INTO guest_sessions(id,token_hash,csrf_hash,created_at,expires_at) VALUES (?,?,?,?,?)',
                [$sessionId, $this->security->digest('guest', $token), $this->security->digest('csrf', $csrf), $now, $expires]);
            $this->store->execute('INSERT INTO guest_players(id,guest_session_id,display_name,expires_at) VALUES (?,?,?,?)',
                [$playerId, $sessionId, $name, $expires]);
            return ['token' => $token, 'csrf_token' => $csrf, 'expires_at' => $expires,
                'guest' => ['guest_session_id' => $sessionId, 'guest_player_id' => $playerId, 'display_name' => $name]];
        });
    }

    public function guestProfile(Principal $principal): array
    {
        $now = $this->clock->now();
        $row = $principal->kind === 'guest' && IdentityRows::setting($this->store, 'guests_enabled', true) === true
            ? $this->store->one(
                'SELECT p.id AS player_id,p.display_name,min(p.expires_at,s.expires_at) AS expires_at
                 FROM guest_sessions s JOIN guest_players p ON p.guest_session_id=s.id
                 WHERE s.id=? AND p.id=? AND s.revoked_at IS NULL AND s.expires_at>? AND p.expires_at>?',
                [$principal->sessionId, $principal->playerId, $now, $now],
            ) : null;
        return $row ?? throw new ApplicationError('AUTH_REQUIRED', 401);
    }

    public function logoutGuest(Principal $principal): void
    {
        $this->store->write(function () use ($principal): void {
            $this->guestProfile($principal);
            $this->store->execute('UPDATE guest_sessions SET revoked_at=? WHERE id=?',
                [$this->clock->now(), $principal->sessionId]);
        });
    }

    private function guest(#[\SensitiveParameter] ?string $token): ?Principal
    {
        if (!$this->security->isToken($token) || IdentityRows::setting($this->store, 'guests_enabled', true) !== true) {
            return null;
        }
        $now = $this->clock->now();
        $row = $this->store->one(
            'SELECT s.id,s.csrf_hash,s.expires_at,p.id AS player_id FROM guest_sessions s JOIN guest_players p ON p.guest_session_id = s.id
             WHERE s.token_hash = ? AND s.revoked_at IS NULL AND s.expires_at > ? AND p.expires_at > ?',
            [$this->security->digest('guest', $token), $now, $now],
        );
        return $row === null ? null : new Principal('guest', $row['id'], 'guest:' . $row['id'], null, $row['player_id'], null,
            $row['csrf_hash'], null, $row['expires_at']);
    }

    private function session(#[\SensitiveParameter] ?string $token, bool $touchSession): ?Principal
    {
        if (!$this->security->isToken($token)) {
            return null;
        }
        $now = $this->clock->now();
        $row = IdentityRows::liveSession($this->store, 'token', $this->security->digest('session', $token), $now);
        if ($row === null) {
            return null;
        }
        if ($touchSession && $row['last_seen_at'] <= $now - IdentityRows::TOUCH_INTERVAL) {
            $row = $this->store->write(function () use ($row): ?array {
                $now = $this->clock->now();
                $current = IdentityRows::liveSession($this->store, 'id', $row['session_id'], $now);
                if ($current !== null) {
                    $this->store->execute('UPDATE sessions SET last_seen_at = ? WHERE id = ? AND last_seen_at < ?',
                        [$now, $row['session_id'], $now]);
                }
                return $current;
            });
            if ($row === null) {
                return null;
            }
        }
        return new Principal(IdentityRows::sessionKind($row), $row['session_id'], 'account:' . $row['account_id'],
            $row['account_id'], $row['player_id'], $row['role'], $row['csrf_hash'], $row['reauthenticated_at'], $row['expires_at']);
    }

    private function issueSession(array $account, int $now, int $expires, ?int $reauthenticatedAt, ?string $resetAuthorization = null): array
    {
        $token = $this->security->token();
        $csrf = $this->security->csrfForToken($token);
        $kind = $resetAuthorization === null ? 'P' : 'U';
        $this->store->execute(
            'INSERT INTO sessions(id,account_id,token_hash,csrf_hash,kind,auth_generation,reset_authorization_id,issued_at,last_seen_at,expires_at,reauthenticated_at)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [$this->ids->newId('s'), $account['account_id'], $this->security->digest('session', $token),
                $this->security->digest('csrf', $csrf), $kind, $account['auth_generation'], $resetAuthorization, $now, $now, $expires, $reauthenticatedAt],
        );
        return ['token' => $token, 'csrf_token' => $csrf, 'expires_at' => $expires, 'account' => IdentityRows::account($account, $kind === 'U')];
    }

    private static function unchangedCredential(array $before, ?array $fresh): bool
    {
        return $fresh !== null && $fresh['status'] === 'active'
            && $before['auth_generation'] === $fresh['auth_generation']
            && hash_equals($before['password_hash'], $fresh['password_hash']);
    }

    private static function invalidCredentials(): ApplicationError
    {
        return new ApplicationError('AUTH_INVALID_CREDENTIALS', 401);
    }

    private static function invalidReset(): ApplicationError
    {
        return new ApplicationError('INVALID_RESET_CREDENTIAL', 401);
    }
}
