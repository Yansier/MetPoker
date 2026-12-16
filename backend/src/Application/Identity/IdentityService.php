<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Chip\ChipAmount;

final class IdentityService
{
    public const INVITATION_TTL = 604_800;
    public const RESET_TTL = 900;

    public function __construct(
        private readonly Store $store,
        private readonly FundsService $funds,
        private readonly Audit $audit,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly Security $security,
    ) {
    }

    /** Prepares native password hashing before the caller takes the database write lock. */
    public function prepareRegistration(
        string $username,
        string $nickname,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $invitationCode = null,
    ): \Closure {
        $name = IdentityInput::username($username);
        $display = IdentityInput::nickname($nickname);
        if ($invitationCode !== null && !$this->security->isToken($invitationCode)) {
            throw new ApplicationError('INVALID_INVITATION', 422);
        }
        $inviteDigest = $invitationCode === null ? null : $this->security->digest('invitation', $invitationCode);
        if ($inviteDigest === null && IdentityRows::setting($this->store, 'registration_open', false) !== true) {
            throw new ApplicationError('REGISTRATION_CLOSED', 403);
        }
        $hash = $this->security->passwordHash($password);

        return fn (): array => $this->store->write(function () use ($name, $display, $inviteDigest, $hash): array {
            $now = $this->clock->now();
            if ($inviteDigest !== null) {
                $consumed = $this->store->execute(
                    'UPDATE invitations SET used_count = 1,used_at = ?
                     WHERE code_hash = ? AND used_count = 0 AND revoked_at IS NULL AND expires_at > ?',
                    [$now, $inviteDigest, $now],
                );
                if ($consumed !== 1) {
                    throw new ApplicationError('INVALID_INVITATION', 422);
                }
            } elseif (IdentityRows::setting($this->store, 'registration_open', false) !== true) {
                throw new ApplicationError('REGISTRATION_CLOSED', 403);
            }
            $account = $this->insertHuman($name, $display, $hash, 'player', false, $now, 'system', null);
            return IdentityRows::account($account);
        });
    }

    public function bootstrapAdmin(string $username, string $nickname, #[\SensitiveParameter] string $password): array
    {
        $name = IdentityInput::username($username);
        $display = IdentityInput::nickname($nickname);
        $existing = $this->existingBootstrap($name);
        if ($existing !== null) {
            return $existing;
        }
        $hash = $this->security->passwordHash($password);
        return $this->store->write(function () use ($name, $display, $hash): array {
            $existing = $this->existingBootstrap($name);
            if ($existing !== null) {
                return $existing;
            }
            $now = $this->clock->now();
            $account = $this->insertHuman($name, $display, $hash, 'admin', false, $now, 'cli', null);
            $this->audit->record('cli', null, 'bootstrap_admin', 'account', $account['account_id']);
            return [...IdentityRows::account($account), 'created' => true];
        });
    }

    public function prepareAdminAccount(
        Principal $admin,
        string $username,
        string $nickname,
        string $role,
        ?string $requestId = null,
    ): \Closure {
        IdentityRows::requireAdmin($this->store, $admin, $this->clock->now());
        $name = IdentityInput::username($username);
        $display = IdentityInput::nickname($nickname);
        if (!in_array($role, ['player', 'admin'], true)) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'role']);
        }
        // The placeholder password is never issued or usable. Account activation requires a reset exchange.
        $hash = $this->security->passwordHash($this->security->token());

        return fn (): array => $this->store->write(function () use ($admin, $name, $display, $role, $hash, $requestId): array {
            $now = $this->clock->now();
            $actor = IdentityRows::requireAdmin($this->store, $admin, $now);
            $account = $this->insertHuman($name, $display, $hash, $role, true, $now, 'account', $actor);
            $this->audit->record('account', $actor, 'account_created', 'account', $account['account_id'], ['role' => $role], $requestId);
            $reset = $this->issueResetFor($account, $now, 'account', $actor, 'initial_activation', $requestId);
            return ['account' => IdentityRows::account($account), ...$reset];
        });
    }

    public function accounts(Principal $admin, ?string $cursor = null, int $limit = 25): array
    {
        IdentityRows::requireAdmin($this->store, $admin, $this->clock->now());
        $limit = self::limit($limit);
        $rows = $this->store->all(
            'SELECT a.*,w.balance AS wallet_balance FROM (' . IdentityRows::ACCOUNT_SELECT . ') a
             JOIN wallets w ON w.player_id=a.player_id WHERE a.account_id > ? ORDER BY a.account_id LIMIT ?',
            [$cursor ?? '', $limit + 1],
        );
        return self::page($rows, $limit, 'account_id', static fn (array $row): array => [
            ...IdentityRows::account($row), 'display_name' => $row['display_name'], 'created_at' => $row['created_at'], 'updated_at' => $row['updated_at'],
            'wallet_balance' => $row['wallet_balance'],
        ]);
    }

    public function setAccountStatus(
        Principal $admin,
        string $accountId,
        string $status,
        string $reason,
        ?string $requestId = null,
    ): array {
        if (!in_array($status, ['active', 'disabled'], true)) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'status']);
        }
        $reason = IdentityInput::reason($reason);
        return $this->store->write(function () use ($admin, $accountId, $status, $reason, $requestId): array {
            $now = $this->clock->now();
            $actor = IdentityRows::requireAdmin($this->store, $admin, $now);
            $account = $this->accountById($accountId);
            if ($account['status'] === $status) {
                return IdentityRows::account($account);
            }
            if ($status === 'disabled') {
                if ($account['role'] === 'admin' && $this->store->one(
                    "SELECT 1 FROM accounts WHERE role = 'admin' AND status = 'active' AND id <> ? LIMIT 1",
                    [$accountId],
                ) === null) {
                    throw new ApplicationError('LAST_ACTIVE_ADMIN', 409);
                }
                $this->store->execute("UPDATE accounts SET status = 'disabled',auth_generation = auth_generation + 1,updated_at = ? WHERE id = ?",
                    [$now, $accountId]);
                IdentityRows::revokeAccountSessions($this->store, $accountId, $now);
            } else {
                $this->store->execute("UPDATE accounts SET status = 'active',updated_at = ? WHERE id = ?", [$now, $accountId]);
            }
            $this->audit->record('account', $actor, 'account_status_changed', 'account', $accountId,
                ['before' => $account['status'], 'after' => $status, 'reason' => $reason], $requestId);
            $account['status'] = $status;
            return IdentityRows::account($account);
        });
    }

    public function issueReset(Principal $admin, string $accountId, string $reason, ?string $requestId = null): array
    {
        $reason = IdentityInput::reason($reason);
        return $this->store->write(function () use ($admin, $accountId, $reason, $requestId): array {
            $now = $this->clock->now();
            $actor = IdentityRows::requireAdmin($this->store, $admin, $now);
            return $this->issueResetFor($this->accountById($accountId), $now, 'account', $actor, $reason, $requestId);
        });
    }

    public function recoverAccount(string $username, string $reason): array
    {
        $username = IdentityInput::username($username);
        $reason = IdentityInput::reason($reason);
        (new RateLimiter($this->store, $this->clock, $this->security))->consume('cli-recovery', $username, 5, 900);
        return $this->store->write(function () use ($username, $reason): array {
            $row = $this->store->one(IdentityRows::ACCOUNT_SELECT . " WHERE a.username = ? AND a.role = 'admin'", [$username]);
            if ($row === null) {
                throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
            }
            return $this->issueResetFor($row, $this->clock->now(), 'cli', null, $reason, null);
        });
    }

    public function issueInvitation(Principal $admin, ?string $requestId = null): array
    {
        return $this->store->write(function () use ($admin, $requestId): array {
            $now = $this->clock->now();
            $actor = IdentityRows::requireAdmin($this->store, $admin, $now);
            $id = $this->ids->newId('invite');
            $code = $this->security->token();
            $expires = $now + self::INVITATION_TTL;
            $this->store->execute('INSERT INTO invitations(id,code_hash,created_by,created_at,expires_at) VALUES (?,?,?,?,?)',
                [$id, $this->security->digest('invitation', $code), $actor, $now, $expires]);
            $this->audit->record('account', $actor, 'invitation_issued', 'invitation', $id, ['expires_at' => $expires], $requestId);
            return [...$this->invitation($id), 'invitation_code' => $code];
        });
    }

    public function invitations(Principal $admin, ?string $cursor = null, int $limit = 25): array
    {
        IdentityRows::requireAdmin($this->store, $admin, $this->clock->now());
        $limit = self::limit($limit);
        $rows = $this->store->all(self::INVITATION_SELECT . ' WHERE id > ? ORDER BY id LIMIT ?', [$cursor ?? '', $limit + 1]);
        return self::page($rows, $limit, 'id', static fn (array $row): array => $row);
    }

    public function revokeInvitation(Principal $admin, string $id, ?string $requestId = null): array
    {
        return $this->store->write(function () use ($admin, $id, $requestId): array {
            $now = $this->clock->now();
            $actor = IdentityRows::requireAdmin($this->store, $admin, $now);
            $existing = $this->invitation($id);
            if ($existing['revoked_at'] === null) {
                $this->store->execute('UPDATE invitations SET revoked_at = ? WHERE id = ? AND revoked_at IS NULL', [$now, $id]);
                $this->audit->record('account', $actor, 'invitation_revoked', 'invitation', $id, [], $requestId);
                $existing['revoked_at'] = $now;
            }
            return $existing;
        });
    }

    public function ownProfile(Principal $principal): array
    {
        $row = IdentityRows::requireSession($this->store, $principal, $this->clock->now());
        return ['player_id' => $row['player_id'], 'kind' => 'human', 'display_name' => $row['display_name'],
            'avatar' => $row['avatar'], 'username' => $row['username']];
    }

    public function updateNickname(Principal $principal, string $nickname, ?string $requestId = null): array
    {
        $nickname = IdentityInput::nickname($nickname);
        return $this->store->write(function () use ($principal, $nickname, $requestId): array {
            $now = $this->clock->now();
            $row = IdentityRows::requireSession($this->store, $principal, $now);
            if ($row['display_name'] !== $nickname) {
                $this->store->execute('UPDATE players SET display_name = ?,updated_at = ? WHERE id = ? AND account_id = ?',
                    [$nickname, $now, $row['player_id'], $row['account_id']]);
                $this->audit->record('account', $row['account_id'], 'nickname_changed', 'player', $row['player_id'],
                    ['before' => $row['display_name'], 'after' => $nickname], $requestId);
            }
            return $this->ownProfile($principal);
        });
    }

    public function publicProfile(string $playerId): array
    {
        $row = $this->store->one(
            "SELECT p.id AS player_id,p.kind,p.display_name,p.avatar,json_extract(b.profile_json,'$.difficulty') AS difficulty
             FROM players p LEFT JOIN bot_profiles b ON b.player_id = p.id WHERE p.id = ?",
            [$playerId],
        );
        if ($row === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        if ($row['kind'] !== 'bot') {
            unset($row['difficulty']);
        }
        return $row;
    }

    private function insertHuman(
        string $username,
        string $displayName,
        #[\SensitiveParameter] string $passwordHash,
        string $role,
        bool $mustChangePassword,
        int $now,
        string $actorKind,
        ?string $actorId,
    ): array {
        if ($this->store->one('SELECT id FROM accounts WHERE username = ?', [$username]) !== null) {
            throw new ApplicationError('USERNAME_TAKEN', 409);
        }
        $accountId = $this->ids->newId('a');
        $playerId = $this->ids->newId('p');
        $this->store->execute(
            "INSERT INTO accounts(id,username,password_hash,role,status,must_change_password,created_at,updated_at) VALUES (?,?,?,?,'active',?,?,?)",
            [$accountId, $username, $passwordHash, $role, (int) $mustChangePassword, $now, $now],
        );
        $this->store->execute(
            "INSERT INTO players(id,kind,account_id,display_name,created_at,updated_at) VALUES (?,'human',?,?,?,?)",
            [$playerId, $accountId, $displayName, $now, $now],
        );
        $amount = IdentityRows::setting($this->store, 'initial_chips', 100_000);
        if (!is_int($amount)) {
            throw new \LogicException('Initial chips setting must be an integer.');
        }
        $this->funds->initialGrant($playerId, ChipAmount::assert($amount), $now, $actorKind, $actorId);
        return $this->accountById($accountId);
    }

    private function issueResetFor(
        array $account,
        int $now,
        string $actorKind,
        ?string $actorId,
        string $reason,
        ?string $requestId,
    ): array {
        if ($account['status'] !== 'active') {
            throw new ApplicationError('ACCOUNT_DISABLED', 403);
        }
        $id = $this->ids->newId('reset');
        $credential = $this->security->token();
        $expires = $now + self::RESET_TTL;
        $generation = $account['auth_generation'] + 1;
        $accountId = $account['account_id'];
        $this->store->execute('UPDATE accounts SET must_change_password = 1,auth_generation = ?,updated_at = ? WHERE id = ?', [$generation, $now, $accountId]);
        IdentityRows::revokeAccountSessions($this->store, $accountId, $now);
        $this->store->execute(
            'INSERT INTO reset_credentials(id,account_id,credential_hash,auth_generation,issued_at,expires_at) VALUES (?,?,?,?,?,?)',
            [$id, $accountId, $this->security->digest('reset', $credential), $generation, $now, $expires],
        );
        $this->audit->record($actorKind, $actorId, 'password_reset_issued', 'account', $accountId,
            ['reset_id' => $id, 'expires_at' => $expires, 'reason' => $reason], $requestId);
        return ['reset_id' => $id, 'reset_credential' => $credential, 'account_id' => $accountId, 'expires_at' => $expires];
    }

    private function existingBootstrap(string $username): ?array
    {
        $same = $this->store->one(IdentityRows::ACCOUNT_SELECT . " WHERE a.username = ? AND a.role = 'admin'", [$username]);
        if ($same !== null) {
            return [...IdentityRows::account($same), 'created' => false];
        }
        if ($this->store->one("SELECT id FROM accounts WHERE role = 'admin' LIMIT 1") !== null) {
            throw new ApplicationError('ADMIN_ALREADY_INITIALIZED', 409);
        }
        return null;
    }

    private function accountById(string $id): array
    {
        return $this->store->one(IdentityRows::ACCOUNT_SELECT . ' WHERE a.id = ?', [$id])
            ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    private const INVITATION_SELECT = 'SELECT id,created_by,created_at,expires_at,max_uses,used_count,used_at,revoked_at FROM invitations';

    private function invitation(string $id): array
    {
        return $this->store->one(self::INVITATION_SELECT . ' WHERE id = ?', [$id])
            ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    private static function limit(int $limit): int
    {
        if ($limit < 1 || $limit > 100) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'limit']);
        }
        return $limit;
    }

    private static function page(array $rows, int $limit, string $key, callable $project): array
    {
        $items = array_slice($rows, 0, $limit);
        return ['items' => array_map($project, $items), 'next_cursor' => count($rows) > $limit ? $items[$limit - 1][$key] : null];
    }
}
